<?php
/* Fills an opcache.file_cache directory in advance. See README.md.
 *
 *   php opcache-build.php [--fpm=php-fpm] [--only=GLOB]... [--exclude=GLOB]... CACHE_DIR PATH...
 *
 *   PATH            a .phxl archive, a directory or a PHP file, at the place where it will run
 *   --fpm=BINARY    make the files for PHP-FPM; without it they are for the command line
 *   --only=GLOB     compile only these files; the path below PATH has to match (repeatable)
 *   --exclude=GLOB  leave these files out (repeatable)
 *
 * PHP puts the list of its functions into the cache ID. PHP-FPM and the command line
 * have different functions, so each of them needs its own run. */

namespace phxl\opcache_build; // a file with a function of the same name could not be compiled

use FilesystemIterator, RecursiveDirectoryIterator, RecursiveIteratorIterator, RuntimeException, Throwable;

const SETTINGS = ['opcache.enable' => '1', 'opcache.enable_cli' => '1', 'opcache.file_cache_only' => '1', 'opcache.file_cache_read_only' => '0',
    'opcache.file_update_protection' => '0', 'opcache.preload' => '', 'memory_limit' => '-1', 'max_execution_time' => '0', 'display_errors' => '0'];

function matches(string $name, array $globs): bool
{
    foreach ($globs as $g) if (fnmatch($g, $name)) return true;
    return false;
}

/** Runs in the PHP that will use the cache. */
function compile(array $job): array
{
    ['cache' => $cache, 'paths' => $paths, 'only' => $only, 'exclude' => $exclude] = $job;
    $done = 0;
    $failed = $made = [];
    foreach ($paths as $path) {
        if (str_ends_with($path, '.phxl') && !extension_loaded('phxl')) { $failed[$path] = 'the phxl extension is not loaded; enable it in php.ini'; continue; }
        $root = str_ends_with($path, '.phxl') ? "phar://$path" : $path;
        $files = is_dir($root) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) : [$root => null];
        foreach ($files as $file => $_) {
            $name = $file === $root ? basename($file) : substr($file, strlen($root) + 1);
            if (!str_ends_with($file, '.php') || str_ends_with($file, '.blade.php') || ($only && !matches($name, $only)) || matches($name, $exclude)) continue;
            try {
                $ok = @opcache_compile_file($file) && opcache_is_script_cached_in_file_cache($file);
            } catch (Throwable $e) {
                $ok = false;
            }
            if ($ok) { $done++; $made[$file] = fileperms($file) & 0666; }
            else $failed[$file] = isset($e) ? $e->getMessage() : (error_get_last()['message'] ?? 'not cached');
            unset($e);
            error_clear_last();
        }
    }

    // OPcache makes its files readable for their owner only. Give them the owner and permissions of the source
    // instead, so that a cached configuration file with passwords stays as private as it was.
    $ids = array_unique(array_map(fn($d) => substr(basename($d), 0, 32), glob("$cache/*", GLOB_ONLYDIR)));
    $dirs = [];
    foreach ($made as $file => $mode) foreach ($ids as $id) {
        if (!is_file($bin = "$cache/$id$file.bin")) continue;
        @chown($bin, fileowner($file)); // works for root only, and only root needs it
        @chgrp($bin, filegroup($file));
        chmod($bin, $mode);
        for ($d = dirname($bin); $d !== $cache && !isset($dirs[$d]); $d = dirname($d)) chmod($d, 0755) && $dirs[$d] = true;
    }
    return ['sapi' => PHP_SAPI, 'version' => PHP_VERSION, 'done' => $done, 'failed' => $failed];
}

/** Sends one request to PHP-FPM and returns the response body. */
function fastcgi(string $socket, array $params): string
{
    $s = stream_socket_client("unix://$socket", $errno, $error, 5) ?: throw new RuntimeException($error);
    stream_set_timeout($s, 3600);
    $record = fn(int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
    $pairs = '';
    foreach ($params as $k => $v) $pairs .= pack('NN', strlen($k) | 0x80000000, strlen($v) | 0x80000000) . $k . $v;
    fwrite($s, $record(1, pack('nCx5', 1, 0)) . implode('', array_map(fn($p) => $record(4, $p), str_split($pairs, 65535))) . $record(4, '') . $record(5, ''));
    $out = '';
    while (strlen($head = (string) stream_get_contents($s, 8)) === 8) {
        ['type' => $type, 'len' => $len, 'pad' => $pad] = unpack('Cv/Ctype/nid/nlen/Cpad/Cx', $head);
        $data = $len ? stream_get_contents($s, $len) : '';
        if ($pad) stream_get_contents($s, $pad);
        if ($type === 6) $out .= $data;
        elseif ($type === 7) fwrite(STDERR, $data);
        elseif ($type === 3) break;
    }
    return explode("\r\n\r\n", $out, 2)[1] ?? '';
}

function run_fpm(string $binary, array $settings, string $job): string
{
    $tmp = sys_get_temp_dir() . '/opcache-build-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0700);
    $user = posix_getpwuid(posix_geteuid())['name'];
    file_put_contents("$tmp/fpm.conf", "[global]\nerror_log = $tmp/log\n[build]\nuser = $user\nlisten = $tmp/socket\npm = static\npm.max_children = 1\nclear_env = no\n");
    $fpm = @proc_open([$binary, '-F', '-R', '-y', "$tmp/fpm.conf", ...$settings], [['file', '/dev/null', 'r'], ['file', "$tmp/out", 'w'], ['file', "$tmp/out", 'a']], $pipes);
    try {
        for ($i = 0; !file_exists("$tmp/socket"); $i++) {
            if (!$fpm) throw new RuntimeException("Cannot run $binary");
            if ($i > 200 || !proc_get_status($fpm)['running']) throw new RuntimeException("$binary did not start:\n" . @file_get_contents("$tmp/log") . @file_get_contents("$tmp/out"));
            usleep(50000);
        }
        return fastcgi("$tmp/socket", ['SCRIPT_FILENAME' => __FILE__, 'REQUEST_METHOD' => 'GET', 'OPCACHE_BUILD_JOB' => $job]);
    } finally {
        if ($fpm) { proc_terminate($fpm); proc_close($fpm); }
        array_map(unlink(...), glob("$tmp/*"));
        rmdir($tmp);
    }
}

function main(array $argv): int
{
    $opt = ['only' => [], 'exclude' => [], 'fpm' => null];
    $args = [];
    foreach (array_slice($argv, 1) as $a) {
        if (!preg_match('~^--(fpm|only|exclude)=(.+)$~', $a, $m)) $args[] = $a;
        elseif ($m[1] === 'fpm') $opt['fpm'] = $m[2];
        else $opt[$m[1]][] = $m[2];
    }
    if (count($args) < 2 || array_filter($args, fn($a) => str_starts_with($a, '-'))) {
        fwrite(STDERR, "usage: opcache-build.php [--fpm=php-fpm] [--only=GLOB]... [--exclude=GLOB]... CACHE_DIR PATH...\n");
        return 1;
    }
    if (PHP_VERSION_ID < 80500) { fwrite(STDERR, "PHP 8.5 or newer is needed\n"); return 1; }
    if (!is_dir($args[0]) && !mkdir($args[0], 0755, true)) return 1;
    foreach ($args as $a) if (realpath($a) === false) { fwrite(STDERR, "$a does not exist\n"); return 1; }
    [$cache, $paths] = [realpath($args[0]), array_map(realpath(...), array_slice($args, 1))];

    $settings = [];
    foreach (['opcache.file_cache' => $cache] + SETTINGS as $k => $v) array_push($settings, '-d', "$k=$v");
    $job = json_encode(['cache' => $cache, 'paths' => $paths, 'only' => $opt['only'], 'exclude' => $opt['exclude']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if ($opt['fpm'] !== null) $out = run_fpm($opt['fpm'], $settings, $job);
    else {
        $p = proc_open([PHP_BINARY, ...$settings, __FILE__], [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes, null, ['OPCACHE_BUILD_JOB' => $job] + getenv());
        $out = stream_get_contents($pipes[1]);
        proc_close($p);
    }
    $r = json_decode($out, true);
    if (!is_array($r)) { fwrite(STDERR, "The build stopped early. $out\n"); return 1; }
    foreach ($r['failed'] as $file => $why) fwrite(STDERR, "failed: $file: $why\n");
    printf("%s: %d files compiled for PHP %s (%s), %d failed\n", $cache, $r['done'], $r['version'], $r['sapi'], count($r['failed']));
    return $r['failed'] || !$r['done'] ? 1 : 0;
}

$job = PHP_SAPI === 'cli' ? getenv('OPCACHE_BUILD_JOB') : ($_SERVER['OPCACHE_BUILD_JOB'] ?? false);
if ($job) echo json_encode(compile(json_decode($job, true)), JSON_INVALID_UTF8_SUBSTITUTE);
elseif (PHP_SAPI === 'cli') {
    try {
        exit(main($argv));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
