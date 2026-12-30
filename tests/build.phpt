--TEST--
phxl_build(): checks, reproducible output, files over the block size, open_basedir
--EXTENSIONS--
phxl
--FILE--
<?php
$f = __DIR__ . '/build.phxl';
foreach ([['/a' => ''], ['a/../b' => ''], ['a//b' => ''], ['' => ''], ['x'], ['a' => 1], ["a\0b" => ''], ['ok' => '']] as $files) {
    try { phxl_build($f, $files, 'a', 'a'); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
}
var_dump(file_exists($f));
mt_srand(1);
$files = [];
for ($i = 0; $i < 400; $i++) $files["d$i/f.php"] = str_repeat(md5((string) $i), mt_rand(0, 100));
$files['big.php'] = random_bytes(700000);
phxl_build($f, $files, 'big.php', 'big.php');
$one = md5_file($f);
phxl_build("$f-2.phxl", array_reverse($files, true), 'big.php', 'big.php');
var_dump($one === md5_file("$f-2.phxl"), glob("$f*.tmp"));
$bad = 0;
foreach ($files as $n => $data) $bad += file_get_contents("phar://$f/$n") !== $data;
var_dump($bad, count(scandir("phar://$f")));
try { @phxl_build('/none/x.phxl', $files, 'big.php', 'big.php'); } catch (Error $e) { echo $e->getMessage(), "\n"; }
mkdir(__DIR__ . '/build_dir');
ini_set('open_basedir', __DIR__ . '/build_dir');
var_dump(@file_get_contents("phar://$f/big.php"), @realpath("phar://$f/big.php"), file_exists("phar://$f/big.php"));
?>
--CLEAN--
<?php @unlink(__DIR__ . '/build.phxl'); @unlink(__DIR__ . '/build.phxl-2.phxl'); @rmdir(__DIR__ . '/build_dir'); ?>
--EXPECT--
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #2 ($files) must map relative, normalized file names to contents
phxl_build(): Argument #3 ($web) must be one of the files
bool(false)
bool(true)
array(0) {
}
int(0)
int(401)
Cannot write /none/x.phxl
bool(false)
bool(false)
bool(false)
