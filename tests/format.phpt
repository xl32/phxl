--TEST--
Archives are little-endian on every machine
--EXTENSIONS--
phxl
--FILE--
<?php
$files = [
    'index.php' => '<?php return __FILE__;', 'a/one.txt' => 'first',
    'a/two.txt' => 'second', 'cli.php' => '<?php return 2;',
];
// built on x86-64
$fixed = base64_decode('
UEhYTAAAAAAAAAAAWgAAAJYAAAADAAAABAAAAAMAAAACAAAAAAAAACi1L/0klm0CAPIHEBOQzxyAsGKDuN0llipEG49sWktS3eRa
JkUW1U2uURV0Ya95vuw1ybqa54ny4v/Ih39w4sIf+A8//s6FG7+c+Q8DAFtEaF5MNLtfAFBRvyi1L/0kJfUAAMA8P3BocCByZXR1
cm4gMjtfX0ZJTEVfXzsBAHLMOkQZgjIotS/9JAUpAABmaXJzdFqPvuQotS/9JAYxAABzZWNvbmQ3AF5N');
$p = __DIR__ . '/format.phxl';

file_put_contents($p, $fixed);
foreach ($files as $name => $data) {
    var_dump(file_get_contents("phar://$p/$name") === $data);
}
unlink($p);

phxl_build($p, $files, 'index.php', 'cli.php');
$h = unpack('a4magic/Vversion/Vcompression/Vpacked/Vsize/Vblocks/Vfiles/Vweb/Vcli/Vreserved', file_get_contents($p));
unset($h['packed']); // depends on the zstd version
echo json_encode($h), "\n";
?>
--CLEAN--
<?php @unlink(__DIR__ . '/format.phxl'); ?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
{"magic":"PHXL","version":0,"compression":0,"size":150,"blocks":3,"files":4,"web":3,"cli":2,"reserved":0}
