#!/usr/bin/env php
<?php
/* Packs a Composer application into one .phxl archive. See README.md.
 *
 *   composer install --no-dev --classmap-authoritative
 *   php -d extension=phxl phxl-pack.php APP_DIR OUT.phxl [options]
 *
 *   --web=FILE      entry point for web requests   (default public/index.php)
 *   --cli=FILE      entry point for the CLI        (default artisan, bin/console, or the web one)
 *   --include=GLOB  also pack these files, relative to APP_DIR (repeatable)
 *   --exclude=GLOB  never pack these files (repeatable, wins over everything)
 *   --keep-docs     keep doc comments, for code that reads them at run time
 *   --list          print the packed files, and the files of used packages that were left out
 */

/** Files of the application itself that are never needed at run time, or must not be shipped. */
const SKIP_APP = ['.*', '*/.*', 'vendor/*', 'node_modules/*', 'storage/*', 'var/*', 'tests/*', '*.md', '*.lock', '*.sqlite*',
    'package*.json', 'phpunit.xml*', 'vite.config.*',
    // built on the server instead: they hold secrets and absolute paths
    'bootstrap/cache/config.php', 'bootstrap/cache/routes-*.php', 'bootstrap/cache/events.php'];
const COMPOSER = ['autoload.php', 'composer/autoload_real.php', 'composer/autoload_static.php', 'composer/autoload_classmap.php', 'composer/ClassLoader.php',
    'composer/InstalledVersions.php', 'composer/installed.php', 'composer/platform_check.php'];

function normalize(string $path): string
{
    $out = [];
    foreach (explode('/', strtr($path, '\\', '/')) as $i => $part) {
        if ($part === '..' && count($out) > 1) array_pop($out);
        elseif ($part !== '.' && $part !== '..' && ($part !== '' || $i === 0)) $out[] = $part;
    }
    return implode('/', $out);
}

function matches(string $name, array $globs): bool
{
    foreach ($globs as $g) if (fnmatch($g, $name)) return true;
    return false;
}

function files_in(string $dir): array
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
    return array_keys(array_filter(iterator_to_array($it), fn($f) => $f->isFile()));
}

/** Removes comments and indentation. Line numbers stay the same, so stack traces still fit the source. */
function strip(string $src, bool $keepDocs = false): string
{
    $src = preg_replace('~^#!.*\n<\?php\b~', "<?php\n", $src); // PHP prints this line when the file is included
    $out = '';
    foreach (PhpToken::tokenize($src) as $t) {
        if ($t->id === T_HALT_COMPILER) return $src; // the data after it is addressed by offset
        $drop = $t->id === T_WHITESPACE || $t->id === T_COMMENT || ($t->id === T_DOC_COMMENT && !$keepDocs);
        $out .= $drop ? (str_repeat("\n", substr_count($t->text, "\n")) ?: ' ') : $t->text;
    }
    return $out;
}

/** Files and directories that $file refers to with __DIR__ or __FILE__: views, language files, data tables. */
function references(string $file, string $code): array
{
    if (!str_contains($code, '__DIR__') && !str_contains($code, '__FILE__')) return [];
    $str = '\s*\.\s*(?:\'[^\']*\'|"[^"$]*"|\\\\?DIRECTORY_SEPARATOR)';
    preg_match_all('~((?:\\\\?dirname\s*\(\s*)*)(__DIR__|__FILE__)((?:\s*(?:,\s*\d+\s*)?\))*)((?:' . $str . ')*)(\s*\.\s*"([^"$\{]*)[$\{]|\s*\.)?~', $code, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $own = dirname($file);
    $found = [];
    foreach ($m as [, $calls, $const, $closers, $strings, $dynamic, $start]) {
        $up = 0;
        preg_match_all('~(?:,\s*(\d+)\s*)?\)~', $closers, $c);
        foreach (array_slice($c[1], 0, substr_count($calls, 'dirname')) as $n) $up += (int) ($n ?: 1);
        $base = $const === '__DIR__' ? $own : $file;
        while ($up-- > 0) $base = dirname($base);
        preg_match_all('~\'([^\']*)\'|"([^"$]*)"|DIRECTORY_SEPARATOR~', $strings, $s, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $tail = implode('', array_map(fn($x) => $x[2] ?? $x[1] ?? '/', $s)) . $start;
        if ($tail === '') continue;
        // "__DIR__.'/data/'.$name" can be any file that starts like that
        $slash = str_ends_with($tail, '/') ? '/' : '';
        $hits = $dynamic === null ? [normalize($base . $tail)] : glob(addcslashes(normalize($base . $tail) . $slash, '*?[]{}\\') . '*');
        foreach ($hits as $hit) {
            if (is_file($hit)) $found[] = $hit;
            // a directory above the file is only a starting point, not a reference to all of it
            elseif (is_dir($hit) && !str_starts_with("$own/", "$hit/") && ($dynamic === null || $tail !== '/')) array_push($found, ...files_in($hit));
        }
    }
    return $found;
}

/** @return array{array<string, string>, string[]} name => contents, and the names that were left out */
function collect(string $root, string $web, array $include, array $exclude, bool $keepDocs): array
{
    $vendor = "$root/vendor";
    $classes = array_map(normalize(...), array_values(array_unique(require "$vendor/composer/autoload_classmap.php")));
    $helpers = is_file("$vendor/composer/autoload_files.php") ? array_map(normalize(...), array_values(require "$vendor/composer/autoload_files.php")) : [];
    $composer = array_filter(array_map(fn($f) => "$vendor/$f", COMPOSER), is_file(...));

    // PHP files without a class are data or scripts, and often included by a computed name
    $scripts = [];
    foreach (glob("$vendor/*/*", GLOB_ONLYDIR) as $pkg) foreach (files_in($pkg) as $f) {
        if (str_ends_with($f, '.php') && !preg_match('~/(tests?|docs?|examples?|\.[^/]*)(/|$)~i', substr($f, strlen($pkg)))) $scripts[] = $f;
    }

    $public = dirname($web);
    $app = [];
    $dirs = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
        fn($f) => !matches(substr($f->getPathname(), strlen($root) + 1) . ($f->isDir() ? '/' : ''), SKIP_APP));
    foreach (new RecursiveIteratorIterator($dirs) as $path => $f) {
        $name = substr($path, strlen($root) + 1);
        // the web server sends the assets itself; PHP only needs its scripts and the asset manifest
        if ($public !== '.' && str_starts_with($name, "$public/") && !preg_match('~\.(php|json)$~', $name)) continue;
        $app[] = $path;
    }
    foreach ($include as $g) foreach (glob("$root/$g") as $f) array_push($app, ...(is_dir($f) ? files_in($f) : [$f]));

    $queue = [...$composer, ...$classes, ...$helpers, ...$scripts, ...$app];
    $files = [];
    while ($queue) {
        $path = array_pop($queue);
        if (!str_starts_with($path, "$root/")) {
            if (in_array($path, $classes, true)) throw new RuntimeException("$path is outside the application; install it as a copy, not as a linked path repository");
            continue;
        }
        $name = substr($path, strlen($root) + 1);
        if (isset($files[$name]) || matches($name, $exclude)) continue;
        $src = file_get_contents($path);
        if (preg_match('~^(#!.*\n)?<\?php\b~', $src) && !str_ends_with($name, '.blade.php')) {
            $src = strip($src, $keepDocs);
            if (!in_array($path, $composer, true)) array_push($queue, ...references($path, $src));
            if (str_contains($src, "$root/")) fwrite(STDERR, "warning: $name contains the build path $root\n");
        }
        $files[$name] = $src;
    }
    ksort($files, SORT_STRING);

    $left = [];
    foreach (glob("$vendor/*/*", GLOB_ONLYDIR) as $pkg) foreach (files_in($pkg) as $f) if (!isset($files[$n = substr($f, strlen($root) + 1)])) $left[] = $n;
    return [$files, $left];
}

function main(array $argv): int
{
    $opt = ['include' => [], 'exclude' => []];
    $args = [];
    foreach (array_slice($argv, 1) as $a) {
        if (!preg_match('~^--(web|cli|include|exclude|keep-docs|list)(?:=(.*))?$~', $a, $m)) $args[] = $a;
        elseif ($m[1] === 'include' || $m[1] === 'exclude') $opt[$m[1]][] = $m[2];
        else $opt[$m[1]] = $m[2] ?? true;
    }
    $root = isset($args[0]) ? realpath($args[0]) : false;
    if (count($args) !== 2 || !$root || str_starts_with($args[0], '--')) { fwrite(STDERR, "usage: phxl-pack.php APP_DIR OUT.phxl [--web=] [--cli=] [--include=]... [--exclude=]... [--keep-docs] [--list]\n"); return 1; }
    $root = strtr($root, '\\', '/');
    if (!str_contains((string) @file_get_contents("$root/vendor/composer/autoload_real.php"), 'setClassMapAuthoritative(true)')) {
        fwrite(STDERR, "The class map is not complete. Run: composer install --no-dev --classmap-authoritative\n"); return 1;
    }
    if ((require "$root/vendor/composer/installed.php")['root']['dev']) fwrite(STDERR, "warning: development packages are installed, use composer install --no-dev\n");

    $web = $opt['web'] ?? 'public/index.php';
    $cli = $opt['cli'] ?? array_find(['artisan', 'bin/console'], fn($f) => is_file("$root/$f")) ?? $web;
    [$files, $left] = collect($root, $web, $opt['include'], $opt['exclude'], isset($opt['keep-docs']));
    $size = phxl_build($args[1], $files, $web, $cli);
    if (isset($opt['list'])) { foreach ($files as $n => $_) echo "+ $n\n"; foreach ($left as $n) echo "- $n\n"; }
    printf("%s: %d files, %.1f MB -> %.2f MB. Left out %d files of vendor/.\n", $args[1], count($files), array_sum(array_map(strlen(...), $files)) / 1e6, $size / 1e6, count($left));
    return 0;
}

if (realpath($argv[0]) === __FILE__) exit(main($argv));
