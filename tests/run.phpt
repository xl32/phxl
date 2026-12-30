--TEST--
Running an archive directly, and with include
--EXTENSIONS--
phxl
--FILE--
<?php
$f = __DIR__ . '/run.phxl';
phxl_build($f, [
    'bin/app' => "#!/usr/bin/env php\n<?php\nrequire_once __DIR__ . '/../lib.php';\necho 'cli ', lib(), ' ', implode(',', array_slice(\$argv, 1)), ' ', __LINE__, \"\\n\";",
    'index.php' => '<?php echo "web\n";', 'lib.php' => '<?php function lib() { return basename(__DIR__); }',
], 'index.php', 'bin/app');
$php = getenv('TEST_PHP_EXECUTABLE') . ' ' . getenv('TEST_PHP_EXTRA_ARGS');
echo shell_exec("$php " . escapeshellarg($f) . ' one two 2>&1');
echo shell_exec("$php -d opcache.enable_cli=1 " . escapeshellarg($f) . ' three 2>&1');
include $f;
file_put_contents($f . '-bad.phxl', 'junk');
echo str_replace(__DIR__, '%', shell_exec("$php " . escapeshellarg("$f-bad.phxl") . ' 2>&1'));
?>
--CLEAN--
<?php @unlink(__DIR__ . '/run.phxl'); @unlink(__DIR__ . '/run.phxl-bad.phxl'); ?>
--EXPECTF--
cli run.phxl one,two 4
cli run.phxl three 4
cli run.phxl  4
%AFatal error: Cannot run %/run.phxl-bad.phxl: not a phxl archive in %s
