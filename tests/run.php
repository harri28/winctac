<?php
// Uso: C:/xampp/php/php.exe tests/run.php
require_once __DIR__ . '/bootstrap.php';

foreach (glob(__DIR__ . '/*_test.php') as $f) {
    require $f;
}

$fallos = 0;
foreach ($GLOBALS['__tests'] as [$nombre, $fn]) {
    try {
        $fn();
        echo "PASS $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "FAIL $nombre\n     " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
$total = count($GLOBALS['__tests']);
echo "\n" . ($total - $fallos) . "/$total pasaron" . ($fallos ? ", $fallos fallaron" : '') . "\n";
exit($fallos ? 1 : 0);
