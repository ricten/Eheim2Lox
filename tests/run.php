<?php
/**
 * Test-Runner ohne Abhaengigkeiten: php tests/run.php
 * Teil 1: Unit-Tests (Konfiguration, Protokoll gegen echte Nachrichten des Filters, Befehle, WebSocket-Rahmen)
 * Teil 2: WebSocket-Client und ein Filter direkt gegen den Fake-Filter; Ende-zu-Ende: der Dienst (eheimd.php im Entwicklungsmodus)
 *         gegen Fake-Filter und Fake-Broker.
 * Teil 3: Healthcheck, Weboberflaeche mit Attrappen, build.sh und ZIP.
 * Nicht getestet werden koennen hier: LoxBerry-Bibliotheken, das echte Aussehen der Oberflaeche, der echte Filter
 * (die Lesewerte sind am echten Geraet geprueft, siehe SPEZIFIKATION.md) und der Dienst auf dem LoxBerry.
 * Feste Ports: 18901 (Fake-Broker), 18902 (Fake-Filter), 18909 (dort lauscht nichts) - nie parallel starten.
 */
$root = dirname(__DIR__);
date_default_timezone_set('Europe/Berlin');
foreach (['Util', 'Logger', 'MqttClient', 'GatewayInfo'] as $c) {
    require_once $root . '/../common/php/' . $c . '.php';
}
foreach (['AppVersion', 'EheimConfig', 'EheimWs', 'EheimProtokoll', 'EheimBefehle', 'EheimGeraet', 'EheimSteuerung'] as $c) {
    require_once $root . '/eheim2lox/bin/lib/' . $c . '.php';
}

$fails = 0;
$count = 0;
function check(string $name, $actual, $expected): void
{
    global $fails, $count;
    $count++;
    if ($actual !== $expected) {
        $fails++;
        echo "FAIL $name: erwartet " . var_export($expected, true) . ", erhalten " . var_export($actual, true) . "\n";
    }
}
function waitFor(callable $f, float $timeout = 10.0): bool
{
    $end = microtime(true) + $timeout;
    while (microtime(true) < $end) {
        if ($f()) {
            return true;
        }
        usleep(100000);
    }
    return false;
}
function startProc(array $cmd, array $env = []): array
{
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/ehm_test_out.txt', 'a'], 2 => ['file', sys_get_temp_dir() . '/ehm_test_err.txt', 'a']], $pipes, null, $env ? array_merge(getenv(), $env) : null);
    return [$p, $pipes];
}
function stopProc(array $pp): void
{
    if (!is_resource($pp[0])) {
        return;
    }
    @proc_terminate($pp[0]);
    foreach ($pp[1] as $h) {
        @fclose($h);
    }
    @proc_close($pp[0]);
}

$dir = str_replace('\\', '/', sys_get_temp_dir() . '/ehm_test_' . getmypid());
@mkdir($dir, 0777, true);

// Echte Nachrichten des Filters (professionel 5e 450, Firmware 1.0.32); MAC, E-Mail und Benutzer durch erfundene ersetzt
const ECHT_FILTER = '{"title":"FILTER_DATA","from":"02:00:00:00:00:01","minFreq":3500,"maxFreq":7100,"maxFreqRglOff":7600,"freq":4800,"freqSoll":4800,"dfs":666,"dfsFaktor":1390,"sollStep":0,"rotSpeed":28,"pumpMode":4,"sync":"","partnerName":"","filterActive":1,"runTime":381890,"actualTime":381890,"serviceHour":4320,"pm_dfs_soll_high":11,"pm_dfs_soll_low":1,"pm_time_high":10,"pm_time_low":10,"nm_dfs_soll_day":10,"nm_dfs_soll_night":0,"end_time_night_mode":390,"start_time_night_mode":1150,"version":76,"isEheim":1,"turnOffTime":0,"turnTimeFeeding":0}';
const ECHT_USRDTA = '{"title":"USRDTA","from":"02:00:00:00:00:01","name":"Filter Aquarium1","aqName":"Becken1","version":4,"language":"DE","timezone":60,"tID":30,"dst":1,"tankconfig":"WITHOUT_THERMO","power":"16","netmode":"ST","host":"eheimdigital","groupID":0,"meshing":1,"firstStart":0,"remote":0,"revision":[1032,1032],"build":["1780398416000","1765354627546"],"latestAvailableRevision":[1032,1032,2046,2046],"firmwareAvailable":0,"emailAddr":"nutzer@example.invalid","stMail":0,"stMailMode":0,"fstTime":0,"sstTime":0,"liveTime":3353040,"usrName":"Testnutzerin","unit":0,"demoUse":0,"sysLED":100,"to":"USER"}';
const MAC = '02:00:00:00:00:01';
// Was nie nach aussen gehen darf (steht in den Nachrichten des Fake-Filters)
const GEHEIM = ['nutzer@example.invalid', 'Testnutzerin', 'TestWLANname', 'EHEIM_Testnetz', 'apgeheim123', '192.0.2.20', '02:00:00:00:00:01', '02:00:00:00:00:02', 'brokerpasswort77'];
$geheimIn = function (string $text): array {
    return array_values(array_filter(GEHEIM, function ($g) use ($text) {
        return stripos($text, $g) !== false;
    }));
};

// ---------------------------------------------------------------- Konfiguration
check('cleanName', [EheimConfig::cleanName('Filter Küche'), EheimConfig::cleanName('  '), strlen(EheimConfig::cleanName(str_repeat('a', 50)))], ['filter_kueche', '', 32]);
check('cleanHost: IP, Name, Port, http:// ws:// und /ws entfernt, Unsinn leer', [EheimConfig::cleanHost('192.0.2.20'), EheimConfig::cleanHost(' http://eheimdigital.local/ '), EheimConfig::cleanHost('ws://192.0.2.20/ws'),
    EheimConfig::cleanHost('192.0.2.20:8080'), EheimConfig::cleanHost('a b'), EheimConfig::cleanHost('x;rm')], ['192.0.2.20', 'eheimdigital.local', '192.0.2.20', '192.0.2.20:8080', '', '']);
$d = EheimConfig::defaults();
check('Standard: kein Filter, 10 s, Befehle gesperrt', [$d['geraete'], $d['intervall'], $d['befehle']], [[], 10, false]);
check('problem: ohne Filter', EheimConfig::problem($d), 'Kein Filter eingetragen und aktiviert.');
$d['geraete'] = [['name' => 'filter', 'host' => '192.0.2.20', 'aktiv' => true]];
check('problem: vollstaendig', EheimConfig::problem($d), '');
$d2 = $d;
$d2['geraete'][] = ['name' => '', 'host' => '192.0.2.21', 'aktiv' => true];
check('problem: Name fehlt', EheimConfig::problem($d2), 'Filter 2: Name fehlt (nur a–z, 0–9, _ und -).');
$d2['geraete'][1]['name'] = 'filter';
check('problem: Name doppelt', EheimConfig::problem($d2), 'Filter 2: Der Name „filter“ ist doppelt.');
$d2['geraete'][1]['name'] = 'status';
check('problem: reservierter Name', EheimConfig::problem($d2), 'Filter 2: Der Name „status“ ist nicht erlaubt (Teil anderer Topics).');
$d2['geraete'][1] = ['name' => 'zwei', 'host' => '', 'aktiv' => true];
check('problem: Adresse fehlt', EheimConfig::problem($d2), 'Filter 2 (zwei): Adresse fehlt oder ist ungültig.');
$d2['geraete'] = [['name' => 'a', 'host' => '192.0.2.20', 'aktiv' => true], ['name' => 'b', 'host' => '192.0.2.21', 'aktiv' => false], ['name' => 'a', 'host' => '192.0.2.22', 'aktiv' => true], ['name' => 'befehl', 'host' => '192.0.2.23', 'aktiv' => true]];
check('aktiveGeraete: inaktive, doppelte und reservierte fallen weg', EheimConfig::aktiveGeraete($d2), [['name' => 'a', 'host' => '192.0.2.20']]);
Util::jsonSave($dir . '/c.json', ['geraete' => [['name' => 'Filter 1', 'host' => 'http://192.0.2.20/', 'aktiv' => 1], ['name' => '', 'host' => ''], 'x', ['name' => 'b', 'host' => '192.0.2.21'], ['name' => 'c', 'host' => '192.0.2.22'],
    ['name' => 'd', 'host' => '192.0.2.23'], ['name' => 'e', 'host' => '192.0.2.24']], 'intervall' => 1, 'befehle' => 1]);
$l = EheimConfig::load($dir . '/c.json');
check('load: Filter bereinigt, leere Zeilen weg, hoechstens vier, Intervall begrenzt', [count($l['geraete']), $l['geraete'][0], $l['geraete'][1]['aktiv'], $l['intervall'], $l['befehle']],
    [4, ['name' => 'filter_1', 'host' => '192.0.2.20', 'aktiv' => true], false, 5, true]);
check('load: fehlende Datei = Standard', EheimConfig::load($dir . '/gibtsnicht.json') == EheimConfig::defaults(), true);
$old = EheimConfig::defaults();
$old['mqtt']['passwort'] = 'altespasswort';
$new = EheimConfig::fromPost($old, ['intervall' => '20', 'geraete' => [['name' => 'Filter', 'host' => '192.0.2.20', 'aktiv' => '1'], ['name' => '', 'host' => ''], ['name' => 'zwei', 'host' => '192.0.2.21']], 'befehle' => '1']);
check('fromPost: Filter (ohne Haken inaktiv), Intervall, Freigabe', [$new['geraete'], $new['intervall'], $new['befehle']],
    [[['name' => 'filter', 'host' => '192.0.2.20', 'aktiv' => true], ['name' => 'zwei', 'host' => '192.0.2.21', 'aktiv' => false]], 20, true]);
check('fromPost: ohne Abschnitt aendert nichts', EheimConfig::fromPost($new, []), $new);
$new2 = EheimConfig::fromPost($new, ['mqtt' => ['eigener_broker' => '1', 'host' => 'broker.lan', 'port' => '1884', 'benutzer' => 'u', 'passwort' => '']]);
check('fromPost: MQTT-Abschnitt behaelt Passwort, andere Abschnitte unveraendert', [EheimConfig::ownBroker($new2), $new2['geraete'][0]['name']], [['broker.lan', 1884, 'u', 'altespasswort'], 'filter']);
check('secrets: nur Passwoerter ab 4 Zeichen', [EheimConfig::secrets($old), EheimConfig::secrets(EheimConfig::defaults())], [['altespasswort'], []]);

// ---------------------------------------------------------------- Protokoll (echte Nachrichten)
check('nachrichten: Objekt, Liste, Unsinn', [count(EheimProtokoll::nachrichten(ECHT_FILTER)), count(EheimProtokoll::nachrichten('[' . ECHT_USRDTA . ',' . ECHT_FILTER . ',{"x":1},7]')),
    EheimProtokoll::nachrichten('<html>'), EheimProtokoll::nachrichten('{"title":5}')], [1, 2, [], []]);
$fd = json_decode(ECHT_FILTER, true);
$f = EheimProtokoll::filter($fd);
check('filter: echte FILTER_DATA (450 im Bio-Modus, nachts 400 l/h)', [$f['modell'], $f['pumpe'], $f['modus'], $f['durchfluss'], $f['frequenz'], $f['drehzahl'], $f['stoerung'], $f['kalibrierung'], $f['verschmutzung'], $f['service_h'], $f['laufzeit_h']],
    ['professionel 5e 450', true, EheimProtokoll::MODUS_BIO, 400, 48.0, 63, 0, false, 5, 4320, 6364]);
check('filter: Einstellungen der Betriebsarten in l/h', [$f['konstant'], $f['manuell_stufe'], $f['bio_tag'], $f['bio_nacht'], $f['bio_tagesbeginn'], $f['bio_nachtbeginn'], $f['puls_hoch'], $f['puls_tief'], $f['puls_zeit_hoch'], $f['puls_zeit_tief'], $f['pause_rest']],
    [400, 5, 840, 400, 390, 1150, 875, 460, 10, 10, 0]);
check('filter: US-Einheit (gal/h)', [EheimProtokoll::filter($fd, 1)['durchfluss'], EheimProtokoll::filter($fd, 1)['bio_tag']], [105, 225]);
check('filter: Pause = Durchfluss 0, Restzeit begrenzt', [EheimProtokoll::filter(['filterActive' => 0, 'turnOffTime' => 9999] + $fd)['durchfluss'], EheimProtokoll::filter(['filterActive' => 0, 'turnOffTime' => 9999] + $fd)['pause_rest']], [0, 1800]);
check('filter: Modelle', [EheimProtokoll::filter(['version' => 74] + $fd)['modell'], EheimProtokoll::filter(['version' => 78] + $fd)['modell'], EheimProtokoll::filter(['version' => 78] + $fd, 0, true)['modell'], EheimProtokoll::filter(['version' => 99] + $fd)['modell']],
    ['professionel 5e 350', 'professionel 5e 700', 'professionel 5e 600T', 'professionel 5e']);
check('filter: unbekanntes Modell = keine l/h-Werte, aber Durchfluss', [EheimProtokoll::filter(['version' => 99] + $fd)['konstant'], EheimProtokoll::filter(['version' => 99] + $fd)['drehzahl'], EheimProtokoll::filter(['version' => 99] + $fd)['durchfluss']], [null, null, 400]);
check('filter: kein FILTER_DATA oder Felder fehlen = null', [EheimProtokoll::filter(['title' => 'USRDTA'] + $fd), EheimProtokoll::filter(['freq' => 'x'] + $fd), EheimProtokoll::filter(array_diff_key($fd, ['dfsFaktor' => 1]))], [null, null, null]);
check('modus: wie die EHEIM-Oberflaeche (1 Konstant, 4/5-7 Bio, 8/9 Puls, 16 Manuell, Fehlerbits egal)', [EheimProtokoll::modus(1), EheimProtokoll::modus(4), EheimProtokoll::modus(6), EheimProtokoll::modus(8), EheimProtokoll::modus(9), EheimProtokoll::modus(16),
    EheimProtokoll::modus(512 + 4), EheimProtokoll::modus(2), EheimProtokoll::modus(64)], [1, 2, 2, 3, 3, 4, 2, 0, 0]);
check('stoerung: Rotor, Luft, Temperatur, andere', [EheimProtokoll::stoerung(4), EheimProtokoll::stoerung(512 + 4), EheimProtokoll::stoerung(768 + 1), EheimProtokoll::stoerung(1280), EheimProtokoll::stoerung(256), EheimProtokoll::stoerung(16384 + 4)], [0, 1, 2, 3, 9, 0]);
check('filter: Kalibrierung aus den oberen Bits', EheimProtokoll::filter(['pumpMode' => 16384 + 1] + $fd)['kalibrierung'], true);
$ge = EheimProtokoll::geraet(json_decode(ECHT_USRDTA, true));
check('geraet: Typ, Namen, Firmware, Update, Einheit; keine E-Mail, kein Benutzer, keine MAC', [$ge, $geheimIn((string)json_encode($ge))],
    [['typ' => 4, 'name' => 'Filter Aquarium1', 'aquarium' => 'Becken1', 'firmware' => '1.0.32', 'update' => false, 'einheit' => 0, 'thermo' => false], []]);
check('geraet: nur USRDTA mit Typ', [EheimProtokoll::geraet(['title' => 'USRDTA']), EheimProtokoll::geraet(json_decode(ECHT_FILTER, true))], [null, null]);
check('firmware: eine oder zwei Revisionen', [EheimProtokoll::firmware([1032, 1032]), EheimProtokoll::firmware([2046, 1032]), EheimProtokoll::firmware([]), EheimProtokoll::firmware('x')], ['1.0.32', '2.0.46 / 1.0.32', '', '']);
check('mac', [EheimProtokoll::mac('02:00:00:00:00:0a'), EheimProtokoll::mac('USER'), EheimProtokoll::mac(5)], ['02:00:00:00:00:0A', '', '']);
check('naechsteStufe: nahe, Gleichstand die kleinere, ausserhalb', [EheimProtokoll::naechsteStufe([400, 460, 515], 470), EheimProtokoll::naechsteStufe([400, 460], 430), EheimProtokoll::naechsteStufe([400, 460], 5000), EheimProtokoll::naechsteStufe([], 1)], [1, 0, 1, -1]);
check('text: Steuerzeichen, Leerraum, 40 Zeichen ohne zerschnittene Umlaute', [EheimProtokoll::text("  A\tB\nC  "), EheimProtokoll::text(str_repeat('ä', 50)) === str_repeat('ä', 40), EheimProtokoll::text(['x'])], ['A B C', true, '']);
check('hhmm und minuten', [EheimProtokoll::hhmm(390), EheimProtokoll::hhmm(1150), EheimProtokoll::minuten('06:30'), EheimProtokoll::minuten('1150'), EheimProtokoll::minuten('24:00'), EheimProtokoll::minuten('1440'), EheimProtokoll::minuten('x')],
    ['06:30', '19:10', 390, 1150, null, null, null]);
check('Anfragen wie die Bibliothek/Weboberflaeche', [EheimProtokoll::anfrage('GET_FILTER_DATA', MAC), EheimProtokoll::pumpe(MAC, false), EheimProtokoll::konstant(MAC, 10), EheimProtokoll::manuell(MAC, 4950)],
    ['{"title":"GET_FILTER_DATA","to":"02:00:00:00:00:01","from":"USER"}', '{"title":"SET_FILTER_PUMP","to":"02:00:00:00:00:01","active":0,"from":"USER"}',
        '{"title":"START_FILTER_NORMAL_MODE_WITH_COMP","to":"02:00:00:00:00:01","flow_rate":10,"from":"USER"}', '{"title":"START_FILTER_NORMAL_MODE_WITHOUT_COMP","to":"02:00:00:00:00:01","frequency":4950,"from":"USER"}']);
check('Anfragen: Puls und Bio (sync und Partner unveraendert)', [EheimProtokoll::puls(MAC, 20, 15, 11, 1), EheimProtokoll::bio(MAC, 10, 0, 390, 1150, 'X', 'Fütterer')],
    ['{"title":"START_FILTER_PULSE_MODE","to":"02:00:00:00:00:01","time_high":20,"time_low":15,"dfs_soll_high":11,"dfs_soll_low":1,"from":"USER"}',
        '{"title":"START_NOCTURNAL_MODE","to":"02:00:00:00:00:01","dfs_soll_day":10,"dfs_soll_night":0,"end_time_night_mode":390,"start_time_night_mode":1150,"sync":"X","partnerName":"Fütterer","from":"USER"}']);

// ---------------------------------------------------------------- WebSocket-Rahmen
check('rahmenLesen: kurz, 126, maskiert, unvollstaendig, zu gross', [EheimWs::rahmenLesen("\x81\x03abc"), EheimWs::rahmenLesen("\x81\x7e\x00\x04abcd")[2], EheimWs::rahmenLesen("\x81\x83" . "\x01\x02\x03\x04" . ("abc" ^ "\x01\x02\x03"))[2],
    EheimWs::rahmenLesen("\x81\x05ab"), EheimWs::rahmenLesen("\x81"), EheimWs::rahmenLesen("\x81\x7f\x00\x00\x00\x00\x7f\x00\x00\x00"), EheimWs::rahmenLesen("\x01\x02ab")[0]],
    [[true, 1, 'abc', 5], 'abcd', 'abc', null, null, false, false]);
check('hostPort', [EheimWs::hostPort('192.0.2.20'), EheimWs::hostPort('127.0.0.1:18902')], [['192.0.2.20', 80], ['127.0.0.1', 18902]]);

// ---------------------------------------------------------------- Befehle
check('parseTopic', [EheimBefehle::parseTopic('eheim/befehl/filter/pumpe'), EheimBefehle::parseTopic('eheim/befehl/filter/pumpe/quittung'), EheimBefehle::parseTopic('eheim/befehl/filter/quittung'), EheimBefehle::parseTopic('eheim/filter/pumpe')],
    [['filter', 'pumpe'], null, null, null]);
check('topicFehler', [EheimBefehle::topicFehler('eheim/befehl/pumpe'), EheimBefehle::topicFehler('eheim/befehl/filter/pumpe/quittung'), EheimBefehle::topicFehler('eheim/befehl/filter/pumpe'), EheimBefehle::topicFehler('fremd/x')],
    ['Topic ungültig, erwartet eheim/befehl/<filter>/<befehl>', null, null, null]);
$bc = EheimConfig::defaults();
check('pruefen: gesperrt, unbekannt', [EheimBefehle::pruefen($bc, true, 'pumpe', '1'), EheimBefehle::pruefen($bc, true, 'neustart', '1')], ['Befehle sind gesperrt (im Plugin unter Einstellungen freigeben)', 'unbekannter Befehl']);
$bc['befehle'] = true;
check('pruefen: unbekannter Filter', EheimBefehle::pruefen($bc, false, 'pumpe', '1'), 'unbekannter Filter (im Plugin eingetragen und aktiv?)');
$ok = function (string $b, string $w) use ($bc): bool {
    return EheimBefehle::pruefen($bc, true, $b, $w) === null;
};
check('pruefen: gueltige Werte', [$ok('pumpe', '0'), $ok('modus', '3'), $ok('modus', 'Bio'), $ok('konstant', '840'), $ok('konstant', '840,5'), $ok('manuell', '15'), $ok('bio_tagesbeginn', '06:30'), $ok('bio_nachtbeginn', '1150'), $ok('puls_zeit_hoch', '300'), $ok('puls_tief', '460.0')],
    [true, true, true, true, true, true, true, true, true, true]);
check('pruefen: ungueltige Werte', [$ok('pumpe', '2'), $ok('modus', '5'), $ok('modus', 'turbo'), $ok('konstant', '0'), $ok('konstant', 'viel'), $ok('manuell', '16'), $ok('manuell', '2.5'), $ok('bio_tagesbeginn', '25:00'), $ok('puls_zeit_tief', '5'), $ok('bio_tag', '-1')],
    [false, false, false, false, false, false, false, false, false, false]);
$n = function (string $b, string $w, array $roh = []) use ($fd) {
    $r = $roh + $fd;
    $r = EheimBefehle::nachricht($b, $w, $r, EheimProtokoll::filter($r), MAC);
    return is_string($r) ? $r : [json_decode($r[0], true), $r[1]];
};
check('nachricht: pumpe', $n('pumpe', '0'), [['title' => 'SET_FILTER_PUMP', 'to' => MAC, 'active' => 0, 'from' => 'USER'], ['pumpe' => false]]);
check('nachricht: konstant 840 = Stufe 10, 600 = naechste Stufe 4 (610)', [$n('konstant', '840')[0]['flow_rate'], $n('konstant', '600')[0]['flow_rate'], $n('konstant', '600')[1]], [10, 4, ['modus' => 1, 'konstant_stufe' => 4]]);
check('nachricht: manuell 6 = 49,5 Hz', $n('manuell', '6'), [['title' => 'START_FILTER_NORMAL_MODE_WITHOUT_COMP', 'to' => MAC, 'frequency' => 4950, 'from' => 'USER'], ['modus' => 4, 'manuell_stufe' => 6]]);
check('nachricht: bio_nacht 460 laesst Tag und Zeiten, sync/Partner zurueck', $n('bio_nacht', '460', ['sync' => 'A', 'partnerName' => 'B'])[0],
    ['title' => 'START_NOCTURNAL_MODE', 'to' => MAC, 'dfs_soll_day' => 10, 'dfs_soll_night' => 1, 'end_time_night_mode' => 390, 'start_time_night_mode' => 1150, 'sync' => 'A', 'partnerName' => 'B', 'from' => 'USER']);
check('nachricht: bio_tagesbeginn 07:00, gleich wie Nachtbeginn = abgelehnt', [$n('bio_tagesbeginn', '07:00')[0]['end_time_night_mode'], $n('bio_tagesbeginn', '1150')], [420, 'Tagesbeginn und Nachtbeginn dürfen nicht gleich sein']);
check('nachricht: puls_zeit_hoch 22 -> 20 (Schritt 5), Rest bleibt', [$n('puls_zeit_hoch', '22')[0], $n('puls_zeit_hoch', '22')[1]],
    [['title' => 'START_FILTER_PULSE_MODE', 'to' => MAC, 'time_high' => 20, 'time_low' => 10, 'dfs_soll_high' => 11, 'dfs_soll_low' => 1, 'from' => 'USER'],
        ['modus' => 3, 'puls_zeit_hoch' => 20, 'puls_zeit_tief' => 10, 'puls_hoch_stufe' => 11, 'puls_tief_stufe' => 1]]);
check('nachricht: modus mit gespeicherten Werten', [$n('modus', '1')[0]['flow_rate'], $n('modus', 'manuell')[0]['frequency'], $n('modus', '3')[0]['time_high'], $n('modus', '2')[0]['dfs_soll_day']], [0, 4800, 10, 10]);
check('nachricht: unbekanntes Modell = abgelehnt', is_string($n('konstant', '600', ['version' => 99])) && str_contains($n('konstant', '600', ['version' => 99]), 'Modell des Filters ist unbekannt'), true);
check('erreicht', [EheimBefehle::erreicht(['modus' => 2], $f), EheimBefehle::erreicht(['modus' => 1], $f), EheimBefehle::erreicht(['gibts' => 1], $f)], [true, false, false]);

// ---------------------------------------------------------------- Prozesse (Fake-Filter, Fake-Broker)
$php = PHP_BINARY;
$phpOpt = [];
$mqPort = 18901;
$gePort = 18902;
$totPort = 18909;            // dort lauscht nichts
$mlog = function () use ($dir): string {
    return (string)@file_get_contents($dir . '/mqtt.log');
};
$glog = function () use ($dir, $gePort): string {
    return (string)@file_get_contents($dir . "/geraet_$gePort.log");
};
$has = function (string $topic, string $val) use ($mlog): bool {
    return (bool)preg_match('/(^|\n)' . preg_quote($topic, '/') . "\t" . preg_quote($val, '/') . '(\r?\n|$)/', $mlog());
};
$inject = function (string $zeilen) use ($dir): void {
    file_put_contents($dir . '/inject.txt', $zeilen);
};
$ctl = function (array $c) use ($dir, $gePort): void {
    file_put_contents($dir . "/geraet_$gePort.ctl", json_encode($c));
};
$ctl([]);
$mqProc = startProc([$php, __DIR__ . '/fake_mqtt.php', (string)$mqPort, $dir]);
$geProc = startProc([$php, __DIR__ . '/fake_eheim.php', (string)$gePort, $dir]);
foreach ([$mqPort, $gePort] as $pt) {
    waitFor(function () use ($pt) {
        $s = @stream_socket_client("tcp://127.0.0.1:$pt", $e, $es, 1);
        if ($s) {
            fclose($s);
        }
        return $s !== false;
    }, 8);
}

// ---------------------------------------------------------------- WebSocket-Client
$ws = new EheimWs();
check('WebSocket: verbinden, erste Nachrichten kommen von selbst', [$ws->verbinden("127.0.0.1:$gePort"), waitFor(function () use ($ws, &$erste) {
    foreach ($ws->lesen() as $t) {
        foreach (EheimProtokoll::nachrichten($t) as $m) {
            $erste[] = $m['title'];
        }
    }
    return in_array('FILTER_DATA', $erste ?? [], true);
}, 5), $erste ?? null], [true, true, ['USRDTA', 'CLOCK', 'NET_ST', 'NET_AP', 'MESH_NETWORK', 'FILTER_DATA']]);
check('WebSocket: ehrlicher User-Agent mit Version', str_contains($glog(), "VERBINDUNG\tEheim2Lox/" . AppVersion::CURRENT . ' (LoxBerry-Plugin)'), true);
$ws->senden(EheimProtokoll::anfrage('GET_FILTER_DATA', MAC));
$antwort = [];
check('WebSocket: Anfrage maskiert gesendet und beantwortet', [waitFor(function () use ($ws, &$antwort) {
    foreach ($ws->lesen() as $t) {
        $antwort = array_merge($antwort, EheimProtokoll::nachrichten($t));
    }
    return $antwort !== [];
}, 5), $antwort[0]['title'] ?? '', str_contains($glog(), "EMPFANGEN\t{\"title\":\"GET_FILTER_DATA\",\"to\":\"02:00:00:00:00:01\",\"from\":\"USER\"}")], [true, 'FILTER_DATA', true]);
$ctl(['modus' => 'trennen']);
check('WebSocket: Gegenstelle trennt = nicht mehr verbunden, Grund', waitFor(function () use ($ws) {
    $ws->lesen();
    return !$ws->verbunden();
}, 5) && $ws->fehler() !== '', true);
$ctl(['modus' => '404']);
check('WebSocket: HTTP 404 statt Handshake', [$ws->verbinden("127.0.0.1:$gePort"), $ws->fehler()], [false, 'Das Gerät meldet HTTP 404 für /ws (ist das eine EHEIM-Digital-Steuerung?)']);
$ctl(['modus' => 'stumm']);
$t0 = microtime(true);
check('WebSocket: kein Handshake = Zeitueberschreitung nach etwa 1 s', [$ws->verbinden("127.0.0.1:$gePort", 1.0), $ws->fehler(), microtime(true) - $t0 < 3], [false, 'Zeitüberschreitung: der Filter antwortet nicht (Strom, WLAN und Adresse prüfen)', true]);
check('WebSocket: nichts am Port = Verbindung nicht moeglich', [$ws->verbinden("127.0.0.1:$totPort", 3.0), $ws->fehler()], [false, 'Verbindung zum Filter nicht möglich (Adresse prüfen)']);
$ctl(['ping' => true, 'liste' => true]);
$ws->verbinden("127.0.0.1:$gePort");
$titel = [];
check('WebSocket: Ping wird mit Pong beantwortet, Nachrichten als Liste', [waitFor(function () use ($ws, $glog, &$titel) {
    foreach ($ws->lesen() as $t) {
        foreach (EheimProtokoll::nachrichten($t) as $m) {
            $titel[] = $m['title'];
        }
    }
    return str_contains($glog(), "PONG");
}, 5), count($titel)], [true, 6]);
$ws->schliessen();

// ---------------------------------------------------------------- Ein Filter direkt (ohne Dienst)
$tl = new Logger(null, 't', 't', true);
$ctl([]);
$ger = new EheimGeraet('filter', "127.0.0.1:$gePort", $tl);
check('Geraet: einmal lesen', [$ger->lesenEinmal(), $ger->online, $ger->filter['modell'] ?? '', $ger->filter['durchfluss'] ?? null, $ger->info['firmware'] ?? '', $ger->info['name'] ?? ''], [true, true, 'professionel 5e 450', 400, '1.0.32', 'Testfilter']);
$ctl(['typ' => 18]);
$g2 = new EheimGeraet('x', "127.0.0.1:$gePort", $tl);
check('Geraet: an der Adresse kein Filter = Grund mit Geraetetyp', [$g2->lesenEinmal(3.0), $g2->fehler], [false, 'An dieser Adresse ist kein EHEIM professionel 5e (gefunden: classicVARIO+e)']);
$ctl(['typ' => 18, 'zwei_filter' => true]);
$g2 = new EheimGeraet('x', "127.0.0.1:$gePort", $tl);
check('Geraet: Adresse ist ein anderes Geraet mit einem Filter im EHEIM-Netz = dieser Filter', [$g2->lesenEinmal(3.0), str_contains($glog(), '"to":"02:00:00:00:00:02"') || $g2->filter !== null], [true, true]);
$ctl(['zwei_filter' => true]);
$g2 = new EheimGeraet('x', "127.0.0.1:$gePort", $tl);
check('Geraet: Adresse ist selbst ein Filter, zweiter im Netz = der an der Adresse', $g2->lesenEinmal(3.0), true);
$ctl(['modus' => 'still']);
$g2 = new EheimGeraet('x', "127.0.0.1:$gePort", $tl);
check('Geraet: Handshake, aber keine Daten = Grund', [$g2->lesenEinmal(2.0), $g2->fehler], [false, 'Das Gerät hat keine Filterdaten geschickt (ist das ein EHEIM professionel 5e?)']);
$ctl([]);
// Dauerbetrieb: pflegen() im Takt, Ausfall, Wiederkehr
$ger = new EheimGeraet('filter', "127.0.0.1:$gePort", $tl);
$lauf = function (float $sek) use ($ger): void {
    $ende = microtime(true) + $sek;
    while (microtime(true) < $ende) {
        $ger->pflegen(microtime(true), 1);
        usleep(50000);
    }
};
@unlink($dir . "/geraet_$gePort.log");
$lauf(3.5);
check('pflegen: eine Verbindung, Abfrage im Takt', [$ger->online, substr_count($glog(), 'VERBINDUNG'), substr_count($glog(), 'GET_FILTER_DATA') >= 2, substr_count($glog(), 'GET_FILTER_DATA') <= 4], [true, 1, true, true]);
$ctl(['modus' => 'trennen']);
$lauf(0.5);
check('pflegen: Verbindung weg, nach einem Fehlschlag noch online', [$ger->online, $ger->fehler !== ''], [true, true]);
$lauf(2.5);
check('pflegen: zweiter Fehlschlag = offline', $ger->online, false);
$ctl([]);
$lauf(5);
check('pflegen: kommt wieder', [$ger->online, $ger->fehler], [true, '']);
$ger->schliessen();
$tot = new EheimGeraet('tot', "127.0.0.1:$totPort", $tl);
$tot->pflegen(microtime(true), 5);
check('pflegen: nie erreichbar = sofort offline', [$tot->online, $tot->abgefragt, $tot->filter], [false, true, null]);

// ---------------------------------------------------------------- Ende-zu-Ende: Dienst
$e2e = $dir . '/e2e';
@mkdir($e2e, 0777, true);
$conf = EheimConfig::defaults();
$conf['geraete'] = [['name' => 'filter', 'host' => "127.0.0.1:$gePort", 'aktiv' => true]];
$conf['intervall'] = 2;
$conf['mqtt']['passwort'] = 'brokerpasswort77';
Util::jsonSave($e2e . '/eheim.json', $conf);
@unlink($dir . '/mqtt.log');
@unlink($dir . "/geraet_$gePort.log");
$ctl(['keepalive' => true]);
$svc = startProc(array_merge([$php], $phpOpt, [dirname(__DIR__) . '/eheim2lox/bin/eheimd.php']), ['EHM_DEV_DIR' => $e2e, 'EHM_DEV_MQTT' => "127.0.0.1:$mqPort", 'EHM_DEV_LOGLEVEL' => 'debug']);
$bl = function () use ($e2e): string {
    return (string)@file_get_contents($e2e . '/eheim.log');
};
$stat = function () use ($e2e): array {
    return Util::jsonLoad($e2e . '/run/status.json');
};
$q = function (string $befehl) use ($mlog): array {
    preg_match_all('#eheim/befehl/' . preg_quote($befehl, '#') . "/quittung\t([^\r\n]*)#", $mlog(), $m);
    return $m[1];
};
check('Dienst: Letzter Wille fuer status/ok, Befehle abonniert', waitFor(function () use ($mlog) {
    return str_contains($mlog(), "CONNECT\teheim_eheim2lox\teheim/status/ok") && str_contains($mlog(), "SUB\teheim/befehl/#");
}, 12), true);
check('Werte: online, Pumpe, Betriebsart, Durchfluss, Verschmutzung', waitFor(function () use ($has) {
    return $has('eheim/filter/online', '1') && $has('eheim/filter/pumpe', '1') && $has('eheim/filter/modus', '2') && $has('eheim/filter/modus_text', 'Bio') && $has('eheim/filter/durchfluss', '400')
        && $has('eheim/filter/frequenz', '48') && $has('eheim/filter/drehzahl', '63') && $has('eheim/filter/verschmutzung', '5') && $has('eheim/filter/service_h', '4320') && $has('eheim/filter/laufzeit_h', '6364');
}, 15), true);
check('Werte: Einstellungen der Betriebsarten, Stoerung, Modell, Firmware, Update', waitFor(function () use ($has) {
    return $has('eheim/filter/konstant', '400') && $has('eheim/filter/manuell_stufe', '5') && $has('eheim/filter/bio_tag', '840') && $has('eheim/filter/bio_nacht', '400') && $has('eheim/filter/bio_tagesbeginn', '390')
        && $has('eheim/filter/bio_nachtbeginn', '1150') && $has('eheim/filter/puls_hoch', '875') && $has('eheim/filter/puls_tief', '460') && $has('eheim/filter/puls_zeit_hoch', '10') && $has('eheim/filter/puls_zeit_tief', '10')
        && $has('eheim/filter/stoerung', '0') && $has('eheim/filter/stoerung_text', 'keine') && $has('eheim/filter/kalibrierung', '0') && $has('eheim/filter/pause_rest', '0') && $has('eheim/filter/fuetterpause_rest', '0')
        && $has('eheim/filter/modell', 'professionel 5e 450') && $has('eheim/filter/firmware', '1.0.32') && $has('eheim/filter/update', '0');
}, 10), true);
check('Lebenszeichen und status/ok = 1', waitFor(function () use ($has, $mlog) {
    return $has('eheim/status/ok', '1') && (bool)preg_match('/eheim\/status\/zaehler\t\d+/', $mlog()) && (bool)preg_match('/eheim\/status\/ts\t\d{10}/', $mlog());
}, 12), true);
$s = $stat();
check('status.json: laeuft, ok, Filter mit Daten und Firmware', [$s['service'] ?? '', $s['ok'] ?? null, $s['geraete']['filter']['online'] ?? null, $s['geraete']['filter']['filter']['durchfluss'] ?? null, $s['geraete']['filter']['info']['firmware'] ?? null, $s['version'] ?? ''],
    ['running', 1, true, 400, '1.0.32', AppVersion::CURRENT]);
check('Abfrage: eine dauerhafte Verbindung, GET_FILTER_DATA im Takt, REQ_KEEP_ALIVE stoert nicht', waitFor(function () use ($glog) {
    return substr_count($glog(), 'GET_FILTER_DATA') >= 3;
}, 15) && substr_count($glog(), 'VERBINDUNG') === 1, true);
check('Abfrage: liest nur (keine Schreibnachricht ohne Befehl)', (bool)preg_match('/"title":"(SET_|START_)/', $glog()), false);
@unlink($dir . '/mqtt.log');
sleep(5);
check('Nur Aenderungen: gleiche Werte werden nicht erneut gesendet', [str_contains($mlog(), "eheim/filter/durchfluss\t"), str_contains($mlog(), "eheim/filter/modell\t")], [false, false]);

// Befehle: ab Werk gesperrt
$inject("eheim/befehl/filter/pumpe\t0\n");
check('Befehl ohne Freigabe: abgelehnt, nichts gesendet', waitFor(function () use ($q) {
    return in_array('abgelehnt: Befehle sind gesperrt (im Plugin unter Einstellungen freigeben)', $q('filter/pumpe'), true);
}, 8) && !preg_match('/"title":"(SET_|START_)/', $glog()), true);
sleep(1);
$conf['befehle'] = true;
Util::jsonSave($e2e . '/eheim.json', $conf);
check('Konfigurationsaenderung ohne Neustart, Verbindung bleibt', waitFor(function () use ($bl) {
    return str_contains($bl(), 'Befehle frei');
}, 5) && substr_count($glog(), 'VERBINDUNG') === 1, true);

$inject("eheim/befehl/filter/pumpe\t0\n");
check('pumpe 0: angenommen, ausgefuehrt, Pause mit Restzeit', [waitFor(function () use ($q) {
    return $q('filter/pumpe') === ['abgelehnt: Befehle sind gesperrt (im Plugin unter Einstellungen freigeben)', 'angenommen', 'ausgefuehrt'];
}, 10), str_contains($glog(), '{"title":"SET_FILTER_PUMP","to":"02:00:00:00:00:01","active":0,"from":"USER"}'), waitFor(function () use ($has) {
    return $has('eheim/filter/pumpe', '0') && $has('eheim/filter/durchfluss', '0') && $has('eheim/filter/pause_rest', '600');
}, 8)], [true, true, true]);
$inject("eheim/befehl/filter/pumpe\t1\n");
check('pumpe 1: laeuft wieder', waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', array_slice($q('filter/pumpe'), 3), true) && $has('eheim/filter/pumpe', '1') && $has('eheim/filter/durchfluss', '400');
}, 10), true);
$inject("eheim/befehl/filter/konstant\t840\n");
check('konstant 840: Stufe 10, Betriebsart Konstant, Durchfluss 840', [waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', $q('filter/konstant'), true) && $has('eheim/filter/modus', '1') && $has('eheim/filter/konstant', '840') && $has('eheim/filter/durchfluss', '840');
}, 10), str_contains($glog(), '"flow_rate":10')], [true, true]);
$n0 = (int)preg_match_all('/"title":"START_/', $glog());
$inject("eheim/befehl/filter/konstant\t850\n");
check('konstant 850 (gleiche Stufe): ausgefuehrt ohne zu senden', waitFor(function () use ($q) {
    return count(array_keys($q('filter/konstant'), 'ausgefuehrt', true)) === 2;
}, 10) && (int)preg_match_all('/"title":"START_/', $glog()) === $n0, true);
$inject("eheim/befehl/filter/manuell\t6\n");
check('manuell 6: 49,5 Hz', waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', $q('filter/manuell'), true) && $has('eheim/filter/modus', '4') && $has('eheim/filter/manuell_stufe', '6') && $has('eheim/filter/frequenz', '49.5');
}, 10), true);
$inject("eheim/befehl/filter/puls_zeit_tief\t30\neheim/befehl/filter/puls_hoch\t980\n");
check('puls_zeit_tief und puls_hoch nacheinander (verschiedene Befehle ersetzen sich nicht)', waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', $q('filter/puls_zeit_tief'), true) && in_array('ausgefuehrt', $q('filter/puls_hoch'), true) && $has('eheim/filter/modus', '3')
        && $has('eheim/filter/puls_zeit_tief', '30') && $has('eheim/filter/puls_hoch', '980');
}, 12) && str_contains($glog(), '"time_high":10,"time_low":30,"dfs_soll_high":14,"dfs_soll_low":1'), true);
$inject("eheim/befehl/filter/bio_nachtbeginn\t20:00\n");
check('bio_nachtbeginn 20:00: Bio mit 1200, Tag bleibt', waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', $q('filter/bio_nachtbeginn'), true) && $has('eheim/filter/modus', '2') && $has('eheim/filter/bio_nachtbeginn', '1200');
}, 10) && str_contains($glog(), '"dfs_soll_day":10,"dfs_soll_night":0,"end_time_night_mode":390,"start_time_night_mode":1200'), true);
$inject("eheim/befehl/filter/modus\t1\n");
check('modus 1: zurueck zu Konstant mit gespeicherter Stufe', waitFor(function () use ($q, $has) {
    return in_array('ausgefuehrt', $q('filter/modus'), true) && $has('eheim/filter/modus_text', 'Konstant');
}, 10) && str_contains($glog(), '"flow_rate":10,'), true);

// Regler: viele Werte schnell hintereinander
sleep(2);
@unlink($dir . '/mqtt.log');
$inject("eheim/befehl/filter/konstant\t460\neheim/befehl/filter/konstant\t515\neheim/befehl/filter/konstant\t565\neheim/befehl/filter/konstant\t610\n");
check('Regler: wartende Werte werden ersetzt, der letzte gilt', waitFor(function () use ($q, $has) {
    $a = $q('filter/konstant');
    return in_array('abgelehnt: durch neueren Befehl ersetzt', $a, true) && in_array('ausgefuehrt', $a, true) && $has('eheim/filter/konstant', '610');
}, 15), true);
$a = $q('filter/konstant');
check('Regler: jeder Befehl bekommt genau eine Schlussquittung', count($a) - count(array_keys($a, 'angenommen', true)), 4);

// Fehler bei Befehlen
$inject("eheim/befehl/filter/manuell\t20\n");
check('manuell 20: abgelehnt, ungueltiger Wert', waitFor(function () use ($q) {
    return in_array('abgelehnt: ungültiger Wert (Stufe 1 bis 15)', $q('filter/manuell'), true);
}, 8), true);
$inject("eheim/befehl/becken2/pumpe\t1\n");
check('unbekannter Filter: abgelehnt', waitFor(function () use ($q) {
    return in_array('abgelehnt: unbekannter Filter (im Plugin eingetragen und aktiv?)', $q('becken2/pumpe'), true);
}, 8), true);
$inject("eheim/befehl/filter/reset\t1\n");
check('unbekannter Befehl: abgelehnt', waitFor(function () use ($q) {
    return in_array('abgelehnt: unbekannter Befehl', $q('filter/reset'), true);
}, 8), true);
$inject("eheim/befehl/pumpe\t1\n");
check('falsch gebautes Topic: Quittung mit Hinweis, Warnung im Log', waitFor(function () use ($q, $bl) {
    return in_array('abgelehnt: Topic ungültig, erwartet eheim/befehl/<filter>/<befehl>', $q('pumpe'), true) && str_contains($bl(), 'Befehl auf eheim/befehl/pumpe abgelehnt');
}, 8), true);
check('eigene Quittungen loesen keine weiteren Quittungen aus', str_contains($mlog(), '/quittung/quittung'), false);
$ctl(['ignorieren' => true]);
$inject("eheim/befehl/filter/bio_tag\t980\n");
check('Filter uebernimmt den Befehl nicht: abgelehnt nach dem Warten', waitFor(function () use ($q) {
    return in_array('abgelehnt: Der Filter hat den Befehl nicht übernommen', $q('filter/bio_tag'), true);
}, 15), true);
$ctl(['stoerung' => 768]);
check('Stoerung am Filter: stoerung 2, Text, status/ok bleibt 1', waitFor(function () use ($has) {
    return $has('eheim/filter/stoerung', '2') && $has('eheim/filter/stoerung_text', 'Luft im Filter');
}, 10) && !$has('eheim/status/ok', '0'), true);
$ctl([]);

// Filter faellt aus
sleep(1);
@unlink($dir . '/mqtt.log');
$ctl(['modus' => 'trennen']);
check('Filter faellt aus: online 0, status/ok 0, Warnung im Log', waitFor(function () use ($has, $bl) {
    return $has('eheim/filter/online', '0') && $has('eheim/status/ok', '0') && str_contains($bl(), 'Neuer Versuch in');
}, 30), true);
check('Letzte Werte bleiben stehen (keine leeren Werte)', (bool)preg_match("/eheim\/filter\/\w+\t\r?\n/", $mlog()), false);
$inject("eheim/befehl/filter/pumpe\t1\n");
check('Befehl waehrend des Ausfalls: abgelehnt, nicht erreichbar', waitFor(function () use ($q) {
    foreach ($q('filter/pumpe') as $x) {
        if (str_starts_with($x, 'abgelehnt: Der Filter ist nicht erreichbar')) {
            return true;
        }
    }
    return false;
}, 10), true);
$ctl([]);
check('Filter kommt wieder: online 1 und status/ok 1', waitFor(function () use ($has) {
    return $has('eheim/filter/online', '1') && $has('eheim/status/ok', '1');
}, 60), true);
check('Log: wieder erreichbar', str_contains($bl(), 'filter: Filter wieder erreichbar'), true);

// zweiter Filter, der nie antwortet
sleep(1);
$conf['geraete'][] = ['name' => 'becken2', 'host' => "127.0.0.1:$totPort", 'aktiv' => true];
Util::jsonSave($e2e . '/eheim.json', $conf);
@unlink($dir . '/mqtt.log');
check('Zweiter Filter nicht erreichbar: becken2/online 0, filter weiter 1, status/ok 0', waitFor(function () use ($has) {
    return $has('eheim/becken2/online', '0') && $has('eheim/status/ok', '0');
}, 20) && !$has('eheim/filter/online', '0'), true);
check('status.json: Fehler nennt den Filter', str_starts_with((string)($stat()['fehler'] ?? ''), 'becken2: Verbindung zum Filter nicht möglich'), true);
$alles = $bl() . $mlog() . (string)@file_get_contents($e2e . '/run/status.json');
check('Log, MQTT und status.json: keine E-Mail, kein Benutzer, keine WLAN-Daten, keine IP oder MAC, kein Passwort', $geheimIn($alles), []);
check('Kein Absturz, keine Fehler in der Hauptschleife', [str_contains($bl(), 'abgestuerzt'), str_contains($bl(), 'Fehler in der Hauptschleife')], [false, false]);

// Einstellungen unvollstaendig
sleep(1);
$conf2 = $conf;
$conf2['geraete'] = [];
Util::jsonSave($e2e . '/eheim.json', $conf2);
@unlink($dir . '/mqtt.log');
check('Ohne Filter: status/ok 0, Grund in status.json', waitFor(function () use ($has, $stat) {
    return $has('eheim/status/ok', '0') && ($stat()['fehler'] ?? '') === 'Kein Filter eingetragen und aktiviert.';
}, 15), true);
check('Lebenszeichen laeuft trotzdem weiter', waitFor(function () use ($mlog) {
    return (bool)preg_match('/eheim\/status\/zaehler\t\d+/', $mlog());
}, 12), true);
stopProc($svc);
stopProc($geProc);
stopProc($mqProc);

// ---------------------------------------------------------------- Healthcheck
$hcDir = $dir . '/hc';
@mkdir("$hcDir/run", 0777, true);
$hc = function (string $arg, ?array $status) use ($php, $root, $hcDir): array {
    $f = "$hcDir/run/status.json";
    @unlink($f);
    if ($status !== null) {
        file_put_contents($f, json_encode($status));
    }
    $p = proc_open([$php, $root . '/eheim2lox/bin/healthcheck', $arg], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['EHM_DEV_DIR' => $hcDir, 'EHM_DEV_RUN' => "$hcDir/run"]));
    $o = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($p);
    return [$o, json_decode($o, true)];
};
$res = function (?array $s) use ($hc): array {
    return $hc('check', $s)[1] ?? [];
};
check('Healthcheck title: nur eine Zeile', trim($hc('title', null)[0]), 'Eheim2Lox: Dienst, MQTT-Broker und Filter');
check('Healthcheck: ohne Statusdatei = Fehler 3', $res(null)['status'] ?? null, 3);
$basis = ['time' => time(), 'mqtt' => 1, 'mqtt_error' => '', 'version' => AppVersion::CURRENT, 'fehler' => '',
    'geraete' => ['filter' => ['online' => true, 'abgefragt' => true, 'fehler' => '', 'filter' => ['stoerung' => 0]], 'becken2' => ['online' => false, 'abgefragt' => false, 'fehler' => '']]];
check('Healthcheck: veraltete Statusdatei = Fehler 3', $res(['time' => time() - 120] + $basis)['status'] ?? null, 3);
check('Healthcheck: kein Broker = Warnung 4', $res(['mqtt' => 0, 'mqtt_error' => 'weg'] + $basis)['status'] ?? null, 4);
check('Healthcheck: kein Filter eingetragen = Info 6', $res(['geraete' => [], 'fehler' => 'Kein Filter eingetragen und aktiviert.'] + $basis)['status'] ?? null, 6);
$j = $res(['geraete' => ['filter' => ['online' => false, 'abgefragt' => true, 'fehler' => 'Zeitüberschreitung: der Filter antwortet nicht']]] + $basis);
check('Healthcheck: Filter nicht erreichbar = Warnung 4, Name und Grund', [$j['status'] ?? null, str_contains($j['result'] ?? '', 'filter (Zeitüberschreitung: der Filter antwortet nicht)')], [4, true]);
$j = $res(['geraete' => ['filter' => ['online' => true, 'abgefragt' => true, 'fehler' => '', 'filter' => ['stoerung' => 1]]]] + $basis);
check('Healthcheck: Stoerung am Filter = Warnung 4 mit Text', [$j['status'] ?? null, $j['result'] ?? ''], [4, 'Störung am Filter: filter (Rotor blockiert)']);
check('Healthcheck: Einstellungen mit Problem = Info 6', $res(['fehler' => 'Filter 2: Name fehlt'] + $basis)['status'] ?? null, 6);
$j = $res($basis);
check('Healthcheck: alles gut = OK 5 mit Zahl und Version', [$j['status'] ?? null, $j['result'] ?? ''], [5, '1 Filter erreichbar, Version ' . AppVersion::CURRENT]);
check('Healthcheck: ohne Logdatei kein logfile', isset($j['logfile']), false);
file_put_contents($hcDir . '/eheim.log', "x\n");
check('Healthcheck: mit Logdatei der Pfad', $res($basis)['logfile'] ?? null, $hcDir . '/eheim.log');
check('Healthcheck: Ausgabe ist genau eine JSON-Zeile', substr_count(rtrim($hc('check', $basis)[0], "\n"), "\n"), 0);

// ---------------------------------------------------------------- Weboberflaeche mit Attrappen der LoxBerry-Bibliotheken
$uiDir = $dir . '/ui';
foreach (['config', 'log', 'data', 'sys', 'dev/run', 'sess'] as $sub) {
    @mkdir("$uiDir/$sub", 0777, true);
}
$uiEnv = function (array $env = []) use ($root, $uiDir): array {
    return array_merge(getenv(), [
        'STUB_INDEX' => $root . '/eheim2lox/webfrontend/htmlauth/index.php', 'STUB_BIN' => $root . '/eheim2lox/bin', 'STUB_CONFIG' => "$uiDir/config",
        'STUB_LOG' => "$uiDir/log", 'STUB_DATA' => "$uiDir/data", 'STUB_SYSCONFIG' => "$uiDir/sys", 'EHM_DEV_DIR' => "$uiDir/dev",
    ], $env);
};
$uiRun = function (string $tab, array $env = []) use ($php, $phpOpt, $root, $uiDir, $uiEnv): array {
    $cmd = array_merge([$php], $phpOpt, ['-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'include_path="' . $root . '/tests/stubs"', '-d', 'session.save_path="' . "$uiDir/sess" . '"', $root . '/tests/ui_page.php', $tab]);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $uiEnv($env));
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    return [$out, $err];
};
$uiPost = function (string $aktion, string $tab = 'test') use ($uiRun): array {
    return $uiRun($tab, ['STUB_POST_AKTION' => $aktion]);
};
$bad = function (string $o, string $e): bool {
    return (bool)preg_match('/(Warning|Notice|Fatal error|Deprecated|Parse error|Uncaught)/', $o . $e);
};
file_put_contents("$uiDir/sys/general.json", json_encode(['Mqtt' => ['Gatewayversion' => 2, 'Udpinport' => '12345']]));
file_put_contents("$uiDir/sys/subscriptions.json", json_encode(['Subscriptions' => [['Id' => 'shellies/#']]]));
file_put_contents("$uiDir/log/test.log", "2026-01-01 <INFO> Testzeile\n");
$uiConf = EheimConfig::defaults();
$uiConf['geraete'] = [['name' => 'filter', 'host' => "127.0.0.1:$gePort", 'aktiv' => true], ['name' => 'becken2', 'host' => '192.0.2.21', 'aktiv' => false]];
$uiConf['befehle'] = true;
$uiConf['mqtt']['passwort'] = 'brokerpasswort77';
Util::jsonSave("$uiDir/dev/eheim.json", $uiConf);
$schreibeStatus = function (array $extra = []) use ($uiDir, $fd, $ge): void {
    $st = ['service' => 'running', 'time' => time(), 'ok' => 1, 'zaehler' => 5, 'ts' => time(), 'mqtt' => 1, 'mqtt_error' => '', 'version' => AppVersion::CURRENT, 'fehler' => '',
        'geraete' => ['filter' => ['online' => true, 'abgefragt' => true, 'fehler' => '', 'ts' => time() - 3, 'filter' => EheimProtokoll::filter($fd), 'info' => $ge],
            'becken3' => ['online' => false, 'abgefragt' => true, 'fehler' => 'Zeitüberschreitung: der Filter antwortet nicht', 'ts' => 0, 'filter' => null, 'info' => null]]];
    file_put_contents("$uiDir/dev/run/status.json", json_encode($extra + $st));
};
$schreibeStatus();
foreach (['einstellungen', 'mqtt', 'loxone', 'filter', 'test', 'logs'] as $tab) {
    [$o, $e] = $uiRun($tab, ['STUB_UDP' => '12345']);
    check("UI $tab: ohne PHP-Warnungen und -Fehler", [$bad($o, $e), $e], [false, '']);
    check("UI $tab: Kopf und Fuss", str_contains($o, '<!--HEADER:') && str_contains($o, '<!--FOOTER-->'), true);
    preg_match('/<!--NAVBAR:(.*?)-->/', $o, $m);
    $nav = json_decode($m[1] ?? '[]', true) ?: [];
    check("UI $tab: Menueleiste mit 6 Eintraegen", count($nav), 6);
    $aktiv = array_values(array_filter($nav, function ($n) {
        return !empty($n['active']);
    }));
    check("UI $tab: genau ein aktiver Eintrag, und zwar dieser", [count($aktiv), $aktiv[0]['URL'] ?? null], [1, '?tab=' . $tab]);
    check("UI $tab: Design System (nojqm gesetzt, lb-content, kein jQuery-Mobile-Rest), kein JavaScript", [str_contains($o, '<!--NOJQM:1-->'), str_contains($o, 'class="lb-content'), str_contains($o, 'data-role='), str_contains($o, 'data-ajax='), stripos($o, '<script') !== false],
        [true, true, false, false, false]);
    check("UI $tab: keine Zugangsdaten und keine privaten Daten im HTML", $geheimIn($o), []);
}
[$o] = $uiRun('einstellungen');
check('UI Einstellungen: vier Filterzeilen, Felder, Schalter, Speichern', [substr_count($o, 'name="geraete['), str_contains($o, 'name="geraete[0][name]" value="filter"'), str_contains($o, 'name="geraete[1][aktiv]" value="1">'), str_contains($o, 'name="geraete[0][aktiv]" value="1" checked'),
    str_contains($o, 'name="intervall"'), str_contains($o, 'name="befehle" value="1" checked'), str_contains($o, 'lb-btn lb-btn-primary')], [12, true, true, true, true, true, true]);
check('UI Einstellungen: leere Zeilen sind nicht aktiv', [str_contains($o, 'name="geraete[2][aktiv]" value="1">'), str_contains($o, 'name="geraete[3][aktiv]" value="1">')], [true, true]);
check('UI Einstellungen: Hinweise (keine Anmeldung, ab Werk gesperrt, Wartungspause)', [str_contains($o, 'keine Anmeldung'), str_contains($o, 'Ab Werk gesperrt'), str_contains($o, 'Wartungspause')], [true, true, true]);
Util::jsonSave("$uiDir/dev/eheim.json", EheimConfig::defaults());
[$o] = $uiRun('einstellungen');
check('UI Einstellungen: ohne Filter eine Warnung', str_contains($o, 'Kein Filter eingetragen und aktiviert.'), true);
Util::jsonSave("$uiDir/dev/eheim.json", $uiConf);
[$o] = $uiRun('loxone', ['STUB_UDP' => '12345']);
check('UI Loxone: Topics fuer den aktiven Filter, Eingangsnamen, Status, nicht fuer inaktive', [str_contains($o, 'eheim/filter/durchfluss'), str_contains($o, 'eheim_filter_verschmutzung'), str_contains($o, 'eheim/status/zaehler'), str_contains($o, 'becken2')],
    [true, true, true, false]);
check('UI Loxone: Befehle mit UDP-Port, Freigabe, Quittung', [str_contains($o, '/dev/udp/&lt;LoxBerry-IP&gt;/12345'), str_contains($o, 'Befehle: <span class="ok">freigegeben</span>'), str_contains($o, 'quittung'), str_contains($o, 'publish eheim/befehl/filter/pumpe 1')],
    [true, true, true, true]);
$fehltUi = [];
foreach (array_keys(EheimBefehle::LISTE) as $b) {
    if (!str_contains($o, 'eheim/befehl/filter/' . $b . '<')) {
        $fehltUi[] = $b;
    }
}
check('UI Loxone: jeder Befehl steht in der Tabelle', $fehltUi, []);
// Jedes Topic, das der Dienst sendet, steht in der Tabelle (Steuerung mit einem Fake-Filter-Zustand)
$st = new EheimSteuerung($tl);
$st->configure($uiConf);
$rp = new ReflectionProperty(EheimSteuerung::class, 'geraete');
$rp->setAccessible(true);
$gg = $rp->getValue($st)['filter'];
$gg->abgefragt = true;
$gg->online = true;
$gg->filter = EheimProtokoll::filter($fd);
$gg->info = $ge;
$fehltTopic = [];
foreach (array_keys($st->werte()) as $t) {
    if (!str_contains($o, '<td>' . $t . '</td>')) {
        $fehltTopic[] = $t;
    }
}
check('UI Loxone: jedes gesendete Topic steht in der Tabelle', [$fehltTopic, count($st->werte())], [[], 28]);
[$o] = $uiRun('mqtt', ['STUB_UDP' => '12345']);
check('UI mqtt: Gateway V2, Abo fehlt, mit Anleitung', str_contains($o, 'Gateway V2: Das Abo „eheim/#“ fehlt'), true);
file_put_contents("$uiDir/sys/subscriptions.json", json_encode(['Subscriptions' => [['Id' => 'eheim/#']]]));
[$o] = $uiRun('mqtt', ['STUB_UDP' => '12345']);
check('UI mqtt: Abo eingetragen, Dienst laeuft, Broker verbunden, Passwort nur "(gesetzt)"', [str_contains($o, 'Gateway V2: eingetragen (eheim/#)'), str_contains($o, '<span class="ok">läuft</span> (Version ' . AppVersion::CURRENT . ')'),
    str_contains($o, '<span class="ok">verbunden</span>'), str_contains($o, 'placeholder="(gesetzt)"')], [true, true, true, true]);
[$o] = $uiRun('filter');
check('UI Filter: Modell, Name, Firmware, Pumpe, Betriebsart, Durchfluss, Verschmutzung, Einstellungen', [str_contains($o, 'professionel 5e 450'), str_contains($o, '„Filter Aquarium1“, Aquarium „Becken1“'), str_contains($o, 'Firmware 1.0.32'),
    str_contains($o, '<span class="ok">läuft</span>'), str_contains($o, '<td>Bio</td>'), str_contains($o, '400 l/h · 48 Hz · 63 %'), str_contains($o, 'Reinigung in 4320 h'),
    str_contains($o, '<tr class="ehm-aktiv"><th>Bio</th><td>Tag 840 l/h ab 06:30 Uhr · Nacht 400 l/h ab 19:10 Uhr'), str_contains($o, 'Jetzt abfragen')], [true, true, true, true, true, true, true, true, true]);
check('UI Filter: nicht erreichbarer Filter mit Grund', str_contains($o, 'nicht erreichbar: Zeitüberschreitung: der Filter antwortet nicht'), true);
$schreibeStatus(['time' => time() - 120]);
[$o] = $uiRun('filter');
check('UI Filter: Dienst laeuft nicht = Hinweis', str_contains($o, 'Der Dienst läuft nicht'), true);
$schreibeStatus();
@unlink("$uiDir/dev/run/abfrage.flag");
$t0 = microtime(true);
[$o, $e] = $uiPost('abfragen', 'test');
$dauerAbfrage = microtime(true) - $t0;
check('UI: Abfrage ohne Antwort des Dienstes: Flag-Datei, wartet hoechstens 8 s, leitet zum Reiter Filter weiter', [$bad($o, $e), file_exists("$uiDir/dev/run/abfrage.flag"), $dauerAbfrage > 7 && $dauerAbfrage < 12, trim($o)],
    [false, true, true, '<!--WEITER:filter-->']);
[$o] = $uiRun('filter', ['STUB_SITZUNG' => '1']);
check('UI: nach der Weiterleitung die Meldung "noch nicht fertig", beim Neuladen nicht mehr', [str_contains($o, 'der Dienst ist noch nicht fertig'), str_contains($uiRun('filter', ['STUB_SITZUNG' => '1'])[0], 'noch nicht fertig')], [true, false]);
@unlink("$uiDir/dev/run/abfrage.flag");
$schreibeStatus();                     // nach 8 s Warten ist der Status sonst fast zu alt („Dienst läuft nicht“)
$dienst = startProc([$php, __DIR__ . '/fake_dienst.php', "$uiDir/dev/run/abfrage.flag", "$uiDir/dev/run/status.json", 'filter']);
[$o, $e] = $uiPost('abfragen', 'filter');
stopProc($dienst);
[$o2] = $uiRun('filter', ['STUB_SITZUNG' => '1']);
check('UI: Abfrage, die der Dienst ausfuehrt: Weiterleitung, Meldung "Werte sind aktuell", Flag-Datei abgeholt', [$bad($o, $e), trim($o), str_contains($o2, 'Abfrage ausgeführt, die Werte sind aktuell.'), file_exists("$uiDir/dev/run/abfrage.flag")],
    [false, '<!--WEITER:filter-->', true, false]);
$schreibeStatus(['time' => time() - 120]);
@unlink("$uiDir/dev/run/abfrage.flag");
[$o] = $uiPost('abfragen', 'filter');
[$o2] = $uiRun('filter', ['STUB_SITZUNG' => '1']);
check('UI: Abfrage ohne laufenden Dienst = Fehlermeldung, keine Flag-Datei', [file_exists("$uiDir/dev/run/abfrage.flag"), trim($o), str_contains($o2, 'Der Dienst läuft nicht. Er wird vom Wächter')], [false, '<!--WEITER:filter-->', true]);
$schreibeStatus();
[$o] = $uiPost('speichern', 'einstellungen');
[$o2] = $uiRun('einstellungen', ['STUB_SITZUNG' => '1']);
check('UI: Speichern leitet zum selben Reiter weiter und meldet es dort', [trim($o), str_contains($o2, 'Einstellungen gespeichert.')], ['<!--WEITER:einstellungen-->', true]);
Util::jsonSave("$uiDir/dev/eheim.json", $uiConf);
[$o] = $uiRun('logs');
check('UI logs: zeigt die Logdatei', str_contains($o, 'Testzeile'), true);
$schreibeStatus();
$geProc2 = startProc([$php, __DIR__ . '/fake_eheim.php', (string)$gePort, $dir]);
$ctl([]);
waitFor(function () use ($gePort) {
    $s = @stream_socket_client("tcp://127.0.0.1:$gePort", $e, $es, 1);
    if ($s) {
        fclose($s);
    }
    return $s !== false;
}, 8);
@unlink($dir . "/geraet_$gePort.log");
[$o, $e] = $uiPost('selbst');
check('UI Test: Selbstpruefung ohne Warnungen, alle Zeilen', [$bad($o, $e), str_contains($o, '<td>Einstellungen</td>'), str_contains($o, '<td>PHP</td>'), str_contains($o, '<td>Filter filter</td>'), str_contains($o, '<td>Broker</td>'),
    str_contains($o, '<td>Gateway-Abo</td>'), str_contains($o, '<td>Dienst</td>')], [false, true, true, true, true, true, true]);
check('UI Test: Selbstpruefung liest den Filter (nur lesend), inaktive nicht', [str_contains($o, 'erreichbar, professionel 5e 450, Bio, 400 l/h, Firmware 1.0.32'), (bool)preg_match('/"title":"(SET_|START_)/', $glog()), str_contains($o, 'becken2'), $geheimIn($o)],
    [true, false, false, []]);
stopProc($geProc2);

// ---------------------------------------------------------------- plugin.cfg, Installationsskripte, Bauen, ZIP
$pcfg = (string)file_get_contents($root . '/eheim2lox/plugin.cfg');
check('plugin.cfg: Identitaet (Autor mit Name und Adresse, Name, Ordner, Titel, Version)', [(bool)preg_match("/\[AUTHOR\]\nNAME=Rico Tengler\nEMAIL=\S+@\S+\n/", $pcfg), str_contains($pcfg, "NAME=eheim2lox\nFOLDER=eheim2lox\nTITLE=Eheim2Lox\n"), str_contains($pcfg, 'VERSION=' . AppVersion::CURRENT . "\n")], [true, true, true]);
check('plugin.cfg: Autoupdate an, RELEASECFG auf raw.githubusercontent.com (main), PRERELEASECFG leer, WEBSITE',
    [str_contains($pcfg, "\nAUTOMATIC_UPDATES=true\n"), str_contains($pcfg, "\nRELEASECFG=https://raw.githubusercontent.com/ricten/Eheim2Lox/main/release.cfg\n"), str_contains($pcfg, "\nPRERELEASECFG=\n"), str_contains($pcfg, "\nWEBSITE=https://github.com/ricten/Eheim2Lox\n")], [true, true, true, true]);
check('plugin.cfg: Loglevel-Auswahl der Plugin-Verwaltung frei', str_contains($pcfg, "\nCUSTOM_LOGLEVELS=true\n"), true);
check('Plugin-Icons als PNG in allen vier Groessen, kein icon.svg, keine release.cfg im Plugin', [is_file($root . '/eheim2lox/icons/icon_64.png') && is_file($root . '/eheim2lox/icons/icon_128.png') && is_file($root . '/eheim2lox/icons/icon_256.png') && is_file($root . '/eheim2lox/icons/icon_512.png'),
    is_file($root . '/eheim2lox/icons/icon.svg'), is_file($root . '/eheim2lox/release.cfg')], [true, false, false]);
check('Abo-Datei: ein Topic je Zeile', file_get_contents($root . '/eheim2lox/config/mqtt_subscriptions.cfg'), "eheim/#\n");
$hart = [];
$typisiert = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/eheim2lox', FilesystemIterator::SKIP_DOTS)) as $fi) {
    if (str_ends_with($fi->getFilename(), '.png')) {
        continue;
    }
    $t = (string)file_get_contents($fi->getPathname());
    if (str_contains($t, '/opt/loxberry')) {
        $hart[] = $fi->getFilename();
    }
    if (str_contains($t, "\r\n")) {
        $hart[] = 'CRLF:' . $fi->getFilename();
    }
    if (str_ends_with($fi->getFilename(), '.php') && preg_match('/\bconst\s+(string|int|array|float|bool)\s+[A-Z_]+\s*=/', $t)) {
        $typisiert[] = $fi->getFilename();
    }
}
check('Keine festen /opt/loxberry-Pfade, nur LF-Zeilenenden im Plugin', $hart, []);
check('Keine typisierten Klassenkonstanten (erst ab PHP 8.3, das Plugin laeuft ab PHP 7.4)', $typisiert, []);
$alles = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $fi) {
    $p = $fi->getPathname();
    if (str_contains($p, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR) || preg_match('/\.(png|zip)$/', $p)) {
        continue;
    }
    $alles .= (string)file_get_contents($p);
}
check('Repo: keine private IP-Adresse (nur 192.0.2.x und 127.0.0.1)', (bool)preg_match('/\b(192\.168|10\.\d+|172\.(1[6-9]|2\d|3[01]))\.\d+\.\d+\b/', $alles), false);
check('Repo: keine echte MAC-Adresse (nur erfundene 02:00:00:…)', (bool)preg_match('/\b(?!02:00:00)[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}\b/', $alles), false);

$bashOk = false;
$pr = @proc_open(['bash', '-c', 'command -v python3 >/dev/null 2>&1 || command -v python >/dev/null 2>&1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
if (is_resource($pr)) {
    stream_get_contents($pp[1]);
    stream_get_contents($pp[2]);
    $bashOk = proc_close($pr) === 0;
}
if ($bashOk) {
    // build.sh in einer Kopie des Repos (sonst entstuende eine echte release.cfg bzw. ein ZIP im Repo)
    $rc = $dir . '/rc';
    $copy = function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $fi) {
            if ($fi === '.' || $fi === '..') {
                continue;
            }
            is_dir("$from/$fi") ? $copy("$from/$fi", "$to/$fi") : copy("$from/$fi", "$to/$fi");
        }
    };
    @mkdir("$rc/eheim", 0777, true);
    copy($root . '/build.sh', "$rc/eheim/build.sh");
    copy($root . '/CHANGELOG.md', "$rc/eheim/CHANGELOG.md");
    $copy($root . '/eheim2lox', "$rc/eheim/eheim2lox");
    $copy(dirname($root) . '/common', "$rc/common");
    $ver = AppVersion::CURRENT;
    $bs = function (string $arg = '') use ($rc): string {
        $cmd = $arg !== '' ? ['bash', 'build.sh', $arg] : ['bash', 'build.sh'];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, "$rc/eheim");
        $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($p);
        return $o;
    };
    $bs();
    check('build.sh: baut beide ZIPs (mit und ohne Version), ohne release.cfg zu schreiben', [file_exists("$rc/eheim/eheim2lox-$ver.zip"), file_exists("$rc/eheim/eheim2lox.zip"), file_exists("$rc/eheim/release.cfg")], [true, true, false]);
    check('build.sh: die beiden ZIPs sind gleich', md5_file("$rc/eheim/eheim2lox-$ver.zip"), md5_file("$rc/eheim/eheim2lox.zip"));
    $bs('release-cfg');
    $cfgtxt = (string)@file_get_contents("$rc/eheim/release.cfg");
    check('build.sh release-cfg: Version, ZIP-Link des Release-Anhangs, Info-Link, LF', [str_contains($cfgtxt, "[AUTOUPDATE]\n"), str_contains($cfgtxt, "\nVERSION=$ver\n"),
        str_contains($cfgtxt, "\nARCHIVEURL=https://github.com/ricten/Eheim2Lox/releases/download/v$ver/eheim2lox-$ver.zip\n"), str_contains($cfgtxt, "\nINFOURL=https://github.com/ricten/Eheim2Lox/releases/tag/v$ver\n"), str_contains($cfgtxt, "\r")], [true, true, true, true, false]);
    $zp = proc_open(['bash', '-c', 'P=$(command -v python3 || command -v python); "$P" -c "import sys,zipfile;z=zipfile.ZipFile(sys.argv[1]);print(chr(10).join(z.namelist()));print(chr(0));print(sum(1 for n in z.namelist() if b\'brokerpasswort77\' in z.read(n)))" "$1"', 'x', "$rc/eheim/eheim2lox-$ver.zip"],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $zpp);
    $zout = str_replace("\r\n", "\n", stream_get_contents($zpp[1]));
    stream_get_contents($zpp[2]);
    proc_close($zp);
    [$zl, $zs] = array_pad(explode("\n\0\n", $zout, 2), 2, '');
    $namen = explode("\n", $zl);
    check('ZIP: plugin.cfg zuerst, Dienst, Healthcheck, gemeinsame Klassen, Weboberflaeche, Installationspruefung', [$namen[0] ?? '', in_array('bin/eheimd.php', $namen, true), in_array('bin/healthcheck', $namen, true), in_array('bin/lib/MqttClient.php', $namen, true),
        in_array('bin/lib/GatewayInfo.php', $namen, true), in_array('bin/lib/EheimWs.php', $namen, true), in_array('webfrontend/htmlauth/index.php', $namen, true), in_array('uninstall/uninstall', $namen, true), in_array('preinstall.sh', $namen, true)],
        ['plugin.cfg', true, true, true, true, true, true, true, true]);
    check('ZIP: keine release.cfg, vier PNG-Icons und kein icon.svg, keine Tests', [in_array('release.cfg', $namen, true), count(array_filter($namen, function ($n) {
        return (bool)preg_match('#^icons/icon_(64|128|256|512)\.png$#', $n);
    })), in_array('icons/icon.svg', $namen, true), count(array_filter($namen, function ($n) {
        return str_contains($n, 'tests/');
    }))], [false, 4, false, 0]);
    check('ZIP: keine Zugangsdaten in den Dateien', trim($zs), '0');
    file_put_contents("$rc/eheim/release.cfg", str_replace("VERSION=$ver", 'VERSION=0.0.1', $cfgtxt));
    check('build.sh: abweichende release.cfg nur als Hinweis (kein Fehler)', str_contains($bs(), 'Hinweis: release.cfg zeigt auf 0.0.1'), true);
} else {
    echo "Hinweis: bash/python fehlen, build.sh-Tests uebersprungen\n";
}

echo "\n$count Pruefungen, $fails Fehler\n";
exit($fails ? 1 : 0);
