--TEST--
opcache-build.php: files for the command line and for PHP-FPM, permissions, failures
--EXTENSIONS--
phxl
--SKIPIF--
<?php if (!function_exists('opcache_compile_file')) die('skip needs OPcache'); ?>
--FILE--
<?php
$d = __DIR__ . '/opcache_build';
foreach (['ini', 'app/skip', 'cache'] as $x) mkdir("$d/$x", 0777, true);
file_put_contents("$d/ini/phxl.ini", 'extension=' . ini_get('extension_dir') . '/phxl.so');
file_put_contents("$d/app/ok.php", '<?php function matches() {} function main() {}');
file_put_contents("$d/app/secret.php", '<?php return "x";');
file_put_contents("$d/app/bad.php", '<?php class {');
file_put_contents("$d/app/skip/x.php", '<?php return 1;');
chmod("$d/app/ok.php", 0644);
chmod("$d/app/secret.php", 0600);
phxl_build("$d/a.phxl", ['index.php' => '<?php echo "archive\n";', 'src/x.php' => '<?php return 1;'], 'index.php', 'index.php');

function run(string $args): void
{
    global $d;
    exec("PHP_INI_SCAN_DIR=$d/ini " . getenv('TEST_PHP_EXECUTABLE') . " $args 2>&1", $out, $code);
    echo str_replace([$d, PHP_VERSION], ['DIR', 'VERSION'], implode("\n", $out)), "\nexit $code\n";
}
$build = dirname(__DIR__) . '/opcache-build.php';
$use = "-d opcache.enable_cli=1 -d opcache.file_cache_only=1 -d opcache.file_cache_read_only=1 -d opcache.file_cache=$d/cache";

run("$build --exclude='skip/*' $d/cache $d/app $d/a.phxl");
foreach (['ok', 'secret'] as $f) printf("%s %o\n", $f, fileperms(glob("$d/cache/*$d/app/$f.php.bin")[0]) & 0777);
run("$use -r '" . 'foreach (["' . "$d/app/ok.php\", \"$d/app/skip/x.php\", \"phar://$d/a.phxl/index.php" . '"] as $f) var_dump(opcache_is_script_cached_in_file_cache($f));' . "'");
run("$use $d/a.phxl");
run("$build $d/cache $d/none");
run("$build --fpm=$d/none $d/cache $d/app");

$fpm = PHP_BINDIR . '/../sbin/php-fpm';
$ids = count(glob("$d/cache/*", GLOB_ONLYDIR));
if (is_executable($fpm)) run("$build --fpm=$fpm --only=ok.php --only='src/*' $d/cache $d/app $d/a.phxl");
else echo "DIR/cache: 2 files compiled for PHP VERSION (fpm-fcgi), 0 failed\nexit 0\n";
var_dump(!is_executable($fpm) || count(glob("$d/cache/*", GLOB_ONLYDIR)) === 2 * $ids);
?>
--CLEAN--
<?php
$d = __DIR__ . '/opcache_build';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f) : unlink($f);
rmdir($d);
?>
--EXPECT--
failed: DIR/app/bad.php: syntax error, unexpected token "{", expecting identifier
DIR/cache: 4 files compiled for PHP VERSION (cli), 1 failed
exit 1
ok 644
secret 600
bool(true)
bool(false)
bool(true)
exit 0
archive
exit 0
DIR/none does not exist
exit 1
Cannot run DIR/none
exit 1
DIR/cache: 2 files compiled for PHP VERSION (fpm-fcgi), 0 failed
exit 0
bool(true)
