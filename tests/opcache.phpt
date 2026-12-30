--TEST--
OPcache caches files of an archive, also when the path contains ".."
--EXTENSIONS--
phxl
--INI--
opcache.enable=1
opcache.enable_cli=1
opcache.file_update_protection=0
--SKIPIF--
<?php if (!function_exists('opcache_get_status')) die('skip needs OPcache'); ?>
--FILE--
<?php
$f = __DIR__ . '/opcache.phxl';
phxl_build($f, ['a.php' => '<?php return __FILE__;', 'v/c/x.php' => '<?php return 1;'], 'a.php', 'a.php');
for ($i = 0; $i < 3; $i++) { include "phar://$f/v/c/../../a.php"; require "phar://$f/v/c/x.php"; }
require_once "phar://$f/v/c/.././../a.php";
var_dump(opcache_is_script_cached("phar://$f/a.php"), opcache_is_script_cached("phar://$f/v/c/x.php"));
foreach (opcache_get_status()['scripts'] as $s) if (str_contains($s['full_path'], '.phxl')) echo basename($s['full_path']), ' hits: ', $s['hits'], "\n";
?>
--CLEAN--
<?php @unlink(__DIR__ . '/opcache.phxl'); ?>
--EXPECTF--
bool(true)
bool(true)
%s.php hits: %d
%s.php hits: %d
