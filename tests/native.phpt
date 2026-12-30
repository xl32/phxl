--TEST--
chdir() and proc_open() in an archive, and files for functions of C libraries
--EXTENSIONS--
phxl
--FILE--
<?php
$f = __DIR__ . '/native.phxl';
phxl_build($f, ['a.php' => '', 'lang/uk/LC_MESSAGES/m.mo' => 'catalog', 'lang/pl/LC_MESSAGES/m.mo' => 'other', 'langx/no' => ''], 'a.php', 'a.php');
chdir('/');
var_dump(chdir("phar://$f"), getcwd() === __DIR__, chdir("phar://$f/lang/uk"), @chdir("phar://$f/none"), @chdir("phar://$f/a.php"), chdir('/'), getcwd());
proc_close(proc_open('pwd', [1 => ['file', __DIR__ . '/native.txt', 'w']], $pipes, "phar://$f/lang"));
var_dump(trim(file_get_contents(__DIR__ . '/native.txt')) === __DIR__);

if (!function_exists('bindtextdomain')) die("skipped\n");
$tmp = __DIR__ . '/native_tmp';
mkdir($tmp);
$run = fn($code) => trim(shell_exec('TMPDIR=' . escapeshellarg($tmp) . ' ' . getenv('TEST_PHP_EXECUTABLE') . ' ' . getenv('TEST_PHP_EXTRA_ARGS') . ' -r ' . escapeshellarg($code) . ' 2>&1'));
$dir = $run("echo bindtextdomain('m', 'phar://$f/lang');");
echo str_replace($tmp, '', preg_replace('~phxl-[\w-]+~', 'phxl-X', $dir)), "\n";
echo file_get_contents("$dir/uk/LC_MESSAGES/m.mo"), ' ', file_get_contents("$dir/pl/LC_MESSAGES/m.mo"), ' ', substr(sprintf('%o', fileperms(dirname($dir))), -3), ' ', count(glob(dirname($dir) . '/*')), "\n";
// a directory that others can write to is refused
chmod(dirname($dir), 0777);
var_dump($run("var_dump(bindtextdomain('m', 'phar://$f/lang'));"));
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/native.phxl');
@unlink(__DIR__ . '/native.txt');
$d = __DIR__ . '/native_tmp';
if (is_dir($d)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $x) $x->isDir() ? rmdir($x) : unlink($x);
    rmdir($d);
}
?>
--EXPECTREGEX--
bool\(true\)
bool\(true\)
bool\(true\)
bool\(false\)
bool\(false\)
bool\(true\)
string\(1\) "\/"
bool\(true\)
(skipped|\/phxl-X\/lang
catalog other 700 1
string\(11\) "bool\(false\)")
