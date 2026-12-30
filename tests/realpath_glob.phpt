--TEST--
realpath(), SplFileInfo::getRealPath() and glob() in an archive, and on other paths
--EXTENSIONS--
phxl
--FILE--
<?php
$f = __DIR__ . '/realpath_glob.phxl';
phxl_build($f, ['config/app.php' => '', 'config/db.php' => '', 'config/x.yaml' => '', 'src/a.php' => ''], 'src/a.php', 'src/a.php');
@symlink($f, __DIR__ . '/realpath_glob_link.phxl');
$r = "phar://$f";
$out = fn($v) => print(str_replace(__DIR__, '%', json_encode($v, JSON_UNESCAPED_SLASHES)) . "\n");
$out([realpath("$r/src/../config//app.php"), realpath("$r/config/"), realpath("$r/"), realpath("$r/none"), realpath('phar:///none.phxl')]);
$out(realpath('phar://' . __DIR__ . '/realpath_glob_link.phxl/src/a.php'));
$out([(new SplFileInfo("$r/src/./a.php"))->getRealPath(), (new SplFileInfo("$r/none"))->getRealPath()]);
foreach (new DirectoryIterator("$r/src") as $x) $out($x->getRealPath());
$rel = fn($l) => str_replace("$r/", '', $l);
$out([$rel(glob("$r/config/*.php")), $rel(glob("$r/*")), $rel(glob("$r/{config,src}/a*.php", GLOB_BRACE)), $rel(glob("$r/*", GLOB_MARK)), glob("$r/none*"), $rel(glob("$r/*/*", GLOB_ONLYDIR)), $rel(glob("$r/s*", GLOB_ONLYDIR))]);
// ordinary paths
$out([realpath(__DIR__ . '/../tests') === __DIR__, realpath(path: __DIR__ . '/none'), (new SplFileInfo(__FILE__))->getRealPath() === __FILE__, count(glob(__DIR__ . '/realpath_glob.ph*t'))]);
try { realpath("a\0b"); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
try { realpath([]); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
?>
--CLEAN--
<?php @unlink(__DIR__ . '/realpath_glob_link.phxl'); @unlink(__DIR__ . '/realpath_glob.phxl'); ?>
--EXPECTF--
["phar://%/realpath_glob.phxl/config/app.php","phar://%/realpath_glob.phxl/config","phar://%/realpath_glob.phxl",false,false]
"phar://%/realpath_glob.phxl/src/a.php"
["phar://%/realpath_glob.phxl/src/a.php",false]
"phar://%/realpath_glob.phxl/src/a.php"
[["config/app.php","config/db.php"],["config","src"],["config/app.php","src/a.php"],["config/","src/"],[],[],["src"]]
[true,false,true,1]
%Srealpath()%s
realpath(): Argument #1 ($path) must be of type string, array given
