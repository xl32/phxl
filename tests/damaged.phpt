--TEST--
Damaged, truncated and newer archives give an error, never wrong data
--EXTENSIONS--
phxl
--FILE--
<?php
$files = ['a.php' => '<?php return 1;', 'b/c.php' => '<?php return 2;', 'b/d.txt' => 'some text', 'e.txt' => ''];
$base = __DIR__ . '/damaged';
phxl_build("$base.phxl", $files, 'a.php', 'b/c.php');
$good = file_get_contents("$base.phxl");
$n = 0;
// every variant gets a new name: a request reads an archive only once
$check = function (string $bytes) use ($files, $base, &$n) {
    file_put_contents($p = "$base-" . $n++ . '.phxl', $bytes);
    $wrong = 0;
    foreach ($files as $name => $data) {
        $got = @file_get_contents("phar://$p/$name");
        if ($got !== $data && $got !== false && $got !== '') $wrong++;
    }
    @scandir("phar://$p/b");
    @glob("phar://$p/*/*");
    unlink($p);
    return $wrong;
};
$wrong = 0;
for ($i = 0; $i < strlen($good); $i++) {
    foreach ([0x01, 0x80, 0xFF] as $bit) {
        $bad = $good;
        $bad[$i] = chr(ord($bad[$i]) ^ $bit);
        $wrong += $check($bad);
    }
    $wrong += $check(substr($good, 0, $i));
}
echo $n > 500 ? "many" : $n, " variants, wrong data: $wrong\n";

$try = function (string $bytes) use ($base) {
    static $i = 0;
    file_put_contents($p = "$base-e" . $i++ . '.phxl', $bytes);
    @file_get_contents("phar://$p/a.php");
    echo explode('stream: ', error_get_last()['message'])[1], "\n";
    unlink($p);
};
$try(substr_replace($good, pack('V', 1), 4, 4));
$try(substr_replace($good, pack('V', 1), 8, 4));
$try('PK' . $good);
$try(substr($good, 0, 60));
$try(substr($good, 0, -1));
$try(substr_replace($good, pack('V', 99), 28, 4));
?>
--CLEAN--
<?php array_map(unlink(...), glob(__DIR__ . '/damaged*.phxl')); ?>
--EXPECT--
many variants, wrong data: 0
unknown format version, a newer phxl extension is needed
unknown compression, a newer phxl extension is needed
not a phxl archive
truncated archive
truncated archive
damaged index
