--TEST--
Ordinary .phar archives still work
--EXTENSIONS--
phxl
phar
--INI--
phar.readonly=0
--FILE--
<?php
$f = __DIR__ . '/phar_test.phar';
$p = new Phar($f);
$p['d/a.php'] = '<?php return basename(__FILE__);';
unset($p);
echo include "phar://$f/d/a.php", "\n";
echo implode(',', scandir("phar://$f/d")), ' ', file_exists("phar://$f/d/none") ? 'yes' : 'no', "\n";
file_put_contents("phar://$f/b.txt", 'new');
echo file_get_contents("phar://$f/b.txt"), "\n";
unlink("phar://$f/b.txt");
var_dump(file_exists("phar://$f/b.txt"));
?>
--CLEAN--
<?php @unlink(__DIR__ . '/phar_test.phar'); ?>
--EXPECT--
a.php
a.php no
new
bool(false)
