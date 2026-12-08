<?php
// Spielt den Dienst bei „Jetzt abfragen“ nach (nur für Tests): php fake_dienst.php <abfrage.flag> <status.json> <gerät>
// Wartet auf die Anforderung der Weboberfläche, holt sie ab und schreibt eine Sekunde später einen Status mit frischer Abfrage.
[, $flag, $statusDatei, $geraet] = $argv;
$bis = microtime(true) + 15;
while (!is_file($flag) && microtime(true) < $bis) {
    usleep(50000);
}
usleep(300000);
@unlink($flag);
sleep(1);
$st = json_decode((string)file_get_contents($statusDatei), true);
$st['time'] = time();
$st['geraete'][$geraet]['ts'] = time();
file_put_contents($statusDatei, json_encode($st));
