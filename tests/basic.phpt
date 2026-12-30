--TEST--
Reading files and directories of an archive
--EXTENSIONS--
phxl
--FILE--
<?php
$f = __DIR__ . '/basic.phxl';
$size = phxl_build($f, [
    'public/index.php' => '<?php return [__DIR__, __FILE__, (require __DIR__ . "/../src/a.php")];',
    'src/a.php' => '<?php return "a";', 'src-x/b.php' => '<?php', 'src/deep/er/c.php' => '<?php return "c";',
    'empty.php' => '', 'empty.txt' => '', 'views/page.html' => str_repeat("line\n", 1000),
], 'public/index.php', 'public/index.php');
$r = "phar://$f";
$out = fn($v) => print(str_replace(__DIR__, '%', json_encode($v, JSON_UNESCAPED_SLASHES)) . "\n");

$out([$size === filesize($f), bin2hex(file_get_contents($f, length: 12))]);
$out(include "$r/public/index.php");
$out([scandir($r), scandir("$r/src"), scandir("$r/src/")]);
$out([is_file("$r/src/a.php"), is_dir("$r/src"), is_dir("$r/src/a.php"), is_dir($r), file_exists("$r/sr"), is_readable("$r/src/a.php"), is_writable("$r/src/a.php")]);
$out([filesize("$r/views/page.html"), filemtime("$r/src/a.php") === filemtime($f), file_get_contents("$r/empty.txt"), include "$r/empty.php"]);
$h = fopen("$r/src/../views//./page.html", 'r');
fseek($h, -5, SEEK_END);
$out([fgets($h), feof($h), fseek($h, 5001), rewind($h), fgets($h), ftell($h)]);
$out(iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r))));
$d = opendir("$r/src"); $a = readdir($d); rewinddir($d); $out($a === readdir($d));

foreach (["$r/none.php", "$r/src", 'phar:///none.phxl/a'] as $p) var_dump(@file_get_contents($p));
echo explode('stream: ', error_get_last()['message'])[1], "\n";
var_dump(@file_put_contents("$r/new.php", 'x'));
echo explode('stream: ', error_get_last()['message'])[1], "\n";
var_dump(@opendir("$r/none"));
?>
--CLEAN--
<?php @unlink(__DIR__ . '/basic.phxl'); ?>
--EXPECT--
[true,"5048584c0000000000000000"]
["phar://%/basic.phxl/public","phar://%/basic.phxl/public/index.php","a"]
[["empty.php","empty.txt","public","src","src-x","views"],["a.php","deep"],["a.php","deep"]]
[true,true,false,true,false,true,false]
[5000,true,"",1]
["line\n",true,-1,true,"line\n",5]
7
true
bool(false)
bool(false)
bool(false)
no such file
bool(false)
.phxl archives are read-only
bool(false)
