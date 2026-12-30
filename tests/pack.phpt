--TEST--
phxl-pack.php: comments, line numbers and references to other files
--EXTENSIONS--
phxl
tokenizer
--FILE--
<?php
$argv[0] = '';
ob_start(); require __DIR__ . '/../phxl-pack.php'; ob_end_clean();
$src = "<?php\n/** doc\n */\nfunction/**/f() { // end\n    return <<<X\n      // kept\n      X . '/* kept */';\n}\n# x\n#[Attr]\nclass A {}\necho __LINE__ ?>\n<!-- /* html */ -->\n";
$s = strip($src);
echo preg_replace('~ +$~m', '', $s), "== ", substr_count($src, "\n") === substr_count($s, "\n") ? 'same lines' : 'BAD', ' ', str_contains(strip($src, true), '/** doc') ? 'docs kept' : 'BAD', "\n";
echo strip($h = "<?php /* a */ __halt_compiler(); /* data"), "\n";
echo json_encode(strip("#!/usr/bin/env php\n<?php\necho __LINE__;")), "\n";

$d = __DIR__ . '/pack_dir';
foreach (['src/A.php', 'src/data/x.php', 'src/data/y.php', 'lang/en/a.json', 'lang/uk/a.json', 'views/one.html', 'views/two.html', 'tests/T.php', 'README.md'] as $f) { @mkdir(dirname("$d/$f"), 0777, true); touch("$d/$f"); }
foreach (["__DIR__ . '/data/x.php'", "__DIR__ . '/data/' . \$n . '.php'", "dirname(__DIR__) . '/lang'", "\\dirname(__FILE__, 2) . \"/views/t\$n\"", "dirname(dirname(__FILE__)).DIRECTORY_SEPARATOR.'views/'.\$x",
    "__DIR__ . '/..'", "dirname(__DIR__)", "__DIR__ . \$x", "__DIR__ . '/none'"] as $code) {
    $r = array_map(fn($f) => substr($f, strlen($d) + 1), references("$d/src/A.php", "<?php f($code);"));
    sort($r);
    echo str_pad($code, 58), json_encode($r, JSON_UNESCAPED_SLASHES), "\n";
}
?>
--CLEAN--
<?php
$d = __DIR__ . '/pack_dir';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f) : unlink($f);
rmdir($d);
?>
--EXPECT--
<?php


function f() {
return <<<X
      // kept
      X . '/* kept */';
}

#[Attr]
class A {}
echo __LINE__ ?>
<!-- /* html */ -->
== same lines docs kept
<?php /* a */ __halt_compiler(); /* data
"<?php\n\necho __LINE__;"
__DIR__ . '/data/x.php'                                   ["src/data/x.php"]
__DIR__ . '/data/' . $n . '.php'                          ["src/data/x.php","src/data/y.php"]
dirname(__DIR__) . '/lang'                                ["lang/en/a.json","lang/uk/a.json"]
\dirname(__FILE__, 2) . "/views/t$n"                      ["views/two.html"]
dirname(dirname(__FILE__)).DIRECTORY_SEPARATOR.'views/'.$x["views/one.html","views/two.html"]
__DIR__ . '/..'                                           []
dirname(__DIR__)                                          []
__DIR__ . $x                                              []
__DIR__ . '/none'                                         []
