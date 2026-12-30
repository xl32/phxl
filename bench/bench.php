<?php
/* php bench.php [size] [pages] [start] [cron] [due] [burst] [calls]     everything without arguments
 *
 * Compares one Laravel application as a directory, a PHAR, a PHAR with gzip and a .phxl archive.
 * The Dockerfile and prepare.sh make the files. */

const NAMES = ['dir' => 'directory', 'app.phar' => 'PHAR', 'app-gzip.phar' => 'PHAR with gzip', 'app.phxl' => 'phxl'];
const FPM_INI = ['opcache.enable' => 1, 'opcache.validate_timestamps' => 0, 'opcache.memory_consumption' => 256, 'opcache.max_accelerated_files' => 20000];

function median(array $a): float { sort($a); return $a[intdiv(count($a), 2)]; }
function ms(int $since): float { return (hrtime(true) - $since) / 1e6; }
function line(string $name, string $format, ...$values): void { printf("- %-34s $format\n", "$name:", ...$values); }

/** Environment of the application. With $cache, the command line uses the opcode files. */
function env(string $id, bool $cache = false, array $more = []): array
{
    return $more + parse_ini_file("/data/$id/env.ini", false, INI_SCANNER_RAW) + ['PATH' => getenv('PATH')] + ($cache ? ['PHP_INI_SCAN_DIR' => "/srv/ini/$id"] : []);
}

function artisan(string $id, array $args, array $env, array $before = [])
{
    return proc_open([...$before, 'php', "/srv/cli/$id.php", ...$args], [['file', '/dev/null', 'r'], ['file', '/tmp/out', 'w'], ['file', '/tmp/out', 'a']], $_, '/srv', $env);
}

/** Wall clock and CPU time of one command, in ms. */
function command(string $id, array $args, array $env, string $expect): array
{
    $cpu = fn() => array_sum(array_map(fn($k, $f) => getrusage(1)[$k] * $f, ['ru_utime.tv_sec', 'ru_stime.tv_sec', 'ru_utime.tv_usec', 'ru_stime.tv_usec'], [1e3, 1e3, 1e-3, 1e-3]));
    $before = $cpu();
    $t = hrtime(true);
    proc_close(artisan($id, $args, $env));
    $wall = ms($t);
    if (!str_contains($out = file_get_contents('/tmp/out'), $expect)) exit("$id: unexpected output: $out");
    return [$wall, $cpu() - $before];
}

/** Sends one FastCGI request. Returns ms and the response, or null if PHP-FPM does not listen yet. */
function request(string $script, string $uri = '/'): ?array
{
    $t = hrtime(true);
    if (!$s = @stream_socket_client('unix:///tmp/fpm.sock')) return null;
    $record = fn(int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
    $params = '';
    foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => $uri === '/ping' ? $uri : '/index.php', 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET', 'QUERY_STRING' => '',
        'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1'] as $k => $v)
        $params .= pack('NN', strlen($k) | 0x80000000, strlen($v) | 0x80000000) . $k . $v;
    fwrite($s, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    $out = '';
    while (strlen($head = (string) stream_get_contents($s, 8)) === 8) {
        ['type' => $type, 'len' => $len, 'pad' => $pad] = unpack('Cv/Ctype/nid/nlen/Cpad/Cx', $head);
        $data = $len + $pad ? stream_get_contents($s, $len + $pad) : '';
        if ($type === 3) break;
        if ($type === 6) $out .= substr($data, 0, $len);
    }
    return [ms($t), $out];
}

/** Starts PHP-FPM with one worker. Returns the process and the ms until it answers a ping. */
function fpm(array $ini, array $env): array
{
    @unlink('/tmp/fpm.sock');
    file_put_contents('/tmp/fpm.conf', "[global]\nerror_log=/tmp/fpm.log\n[www]\nuser=www-data\nlisten=/tmp/fpm.sock\npm=static\npm.max_children=1\nping.path=/ping\nclear_env=no\n");
    $args = ['php-fpm', '-F', '-y', '/tmp/fpm.conf'];
    foreach ($ini + FPM_INI as $k => $v) array_push($args, '-d', "$k=$v");
    $t = hrtime(true);
    $p = proc_open($args, [['file', '/dev/null', 'r'], ['file', '/tmp/out', 'w'], ['file', '/tmp/out', 'a']], $_, '/srv', $env);
    while (!($r = request('/ping', '/ping')) || !str_contains($r[1], 'pong')) {
        if (!proc_get_status($p)['running']) exit(file_get_contents('/tmp/out') . file_get_contents('/tmp/fpm.log'));
        usleep(200);
    }
    return [$p, ms($t)];
}

function stop($p): void { proc_terminate($p); proc_close($p); }

/** Medians of [ready, warming, first page, later page], or null if the page fails. */
function pages(string $id, array $ini, int $runs, ?string $warm = null): ?array
{
    $all = [];
    for ($i = 0; $i < $runs; $i++) {
        [$p, $ready] = fpm($ini, env($id));
        $warming = $warm ? request($warm)[0] : 0;
        [$first, $html] = request("/srv/web/$id.php");
        $later = [];
        for ($k = 0; $k < 40; $k++) $later[] = request("/srv/web/$id.php")[0];
        stop($p);
        if (!str_contains($html, '</html>')) return null;
        foreach ([$ready, $warming, $first, median(array_slice($later, 10)), $ready + $first] as $k => $v) $all[$k][] = $v;
    }
    return array_map('median', $all);
}

function file_cache(string $id): array { return ['opcache.file_cache' => "/srv/opcache/$id", 'opcache.file_cache_read_only' => 1]; }

if (($argv[1] ?? '') === 'run') exit(proc_close(proc_open(['php', "/srv/cli/$argv[2].php", ...array_slice($argv, 3)], [], $_, '/srv', env($argv[2]))));

$sections = array_slice($argv, 1) ?: ['size', 'pages', 'start', 'cron', 'due', 'burst', 'calls'];
echo 'PHP ', PHP_VERSION, ', ', trim(shell_exec('cd /srv && env -i PATH=$PATH ' . 'php /phxl/bench/bench.php run dir --version')), ', ', trim(shell_exec('nproc')), " CPUs\n";
$both = [false => 'no file cache', true => 'file cache'];

if (in_array('size', $sections)) {
    echo "\nSize of ", trim(shell_exec('find /srv/dir -type f | wc -l')), " files\n";
    foreach (NAMES as $id => $name) line($name, '%.1f MB', ($id === 'dir' ? (int) shell_exec('find /srv/dir -type f -printf "%s\n" | awk "{s+=\$1} END {print s}"') : filesize("/srv/$id")) / 1e6);
}

if (in_array('pages', $sections)) {
    echo "\nPHP-FPM, OPcache in shared memory, no timestamp checks: start + first page, and a later page\n";
    foreach (NAMES as $id => $name) foreach ($both as $cache => $label) {
        $r = pages($id, $cache ? file_cache($id) : [], 9);
        line("$name, $label", '%6.1f ms %8.2f ms', $r[4], $r[3]);
    }
    echo "\nThe same with phar.cache_list\n";
    foreach (['app.phar' => 'PHAR', 'app-meta.phar' => 'PHAR with metadata', 'app-gzip-meta.phar' => 'PHAR with gzip and metadata'] as $id => $name) {
        $r = pages($id, ['phar.cache_list' => "/srv/$id"], 5);
        $r ? line($name, '%6.1f ms %8.2f ms', $r[4], $r[3]) : line($name, 'the page fails');
    }
}

if (in_array('start', $sections)) {
    // the scripts of the first page
    file_put_contents('/srv/web/list.php', '<?php echo "\n", json_encode(array_keys(opcache_get_status()["scripts"]));');
    [$p] = fpm([], env('dir'));
    request('/srv/web/dir.php');
    $used = json_decode(strrchr(request('/srv/web/list.php')[1], "\n"));
    stop($p);
    $used = array_values(array_filter($used, fn($f) => str_starts_with($f, '/srv/dir/vendor/') && !str_contains($f, '/vendor/composer/')));
    file_put_contents('/srv/web/warm.php', '<?php foreach (' . var_export($used, true) . ' as $f) opcache_compile_file($f);');
    $preload = ['opcache.preload' => '/srv/web/warm.php', 'opcache.preload_user' => 'www-data'];
    echo "\nPHP-FPM from a directory: ready for requests, first page, later page\n";
    foreach (['nothing else' => [[], null], 'warming script' => [[], '/srv/web/warm.php'], 'preloading' => [$preload, null],
        'file cache' => [file_cache('dir'), null], 'file cache and warming script' => [file_cache('dir'), '/srv/web/warm.php']] as $name => [$ini, $warm]) {
        [$ready, $warming, $first, $later] = pages('dir', $ini, 15, $warm);
        line($name, '%6.1f ms %8.1f ms %8.2f ms', $ready + $warming, $first, $later);
    }
}

foreach (['cron' => ['nothing due', 'No scheduled commands', [], NAMES],
    // the scheduler starts commands in the directory of the application, which cannot be a PHAR
    'due' => ['one command due', 'DONE', ['BENCH_DUE' => '1'], ['dir' => 'directory', 'app.phxl' => 'phxl']]] as $section => [$title, $expect, $more, $names]) {
    if (!in_array($section, $sections)) continue;
    echo "\nartisan schedule:run, $title: wall clock and CPU time\n";
    $r = [];
    for ($i = 0; $i < 21; $i++) foreach ($names as $id => $name) foreach ($both as $cache => $label) {
        foreach (command($id, ['schedule:run'], env($id, $cache, $more), $expect) as $k => $v) $r["$name, $label"][$k][] = $v;
    }
    foreach ($r as $name => [$wall, $cpu]) line($name, '%6.1f ms %8.1f ms', median($wall), median($cpu));
}

if (in_array('burst', $sections)) {
    echo "\n100 x artisan schedule:run at the same moment, nothing due: until the last one has finished\n";
    $r = [];
    for ($i = 0; $i < 3; $i++) foreach (NAMES as $id => $name) foreach ($both as $cache => $label) {
        $env = env($id, $cache);
        $t = hrtime(true);
        $running = [];
        for ($k = 0; $k < 100; $k++) $running[] = artisan($id, ['schedule:run'], $env);
        foreach ($running as $p) if (proc_close($p) !== 0) exit("$id failed");
        $r["$name, $label"][] = ms($t);
    }
    foreach ($r as $name => $all) line($name, '%6.2f s', median($all) / 1000);
}

if (in_array('calls', $sections)) {
    echo "\nFile system calls of artisan schedule:run, nothing due\n";
    foreach (NAMES as $id => $name) foreach ($both as $cache => $label) {
        proc_close(artisan($id, ['schedule:run'], env($id, $cache), ['strace', '-f', '-o', '/tmp/strace']));
        line("$name, $label", '%6d', count(preg_grep('~^\d+ +(openat|open|newfstatat|stat|lstat|statx|fstat|access|faccessat2?|readlink|getdents64|read|pread64|lseek)\(~', file('/tmp/strace'))));
    }
}
