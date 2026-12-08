<?php
/**
 * Fake-Filter fuer die Tests: WebSocket-Server wie EHEIM Digital (ws://127.0.0.1:<port>/ws), mehrere Clients gleichzeitig.
 * Aufruf: php fake_eheim.php <port> <ordner>
 *
 * Schickt nach dem Handshake wie das echte Geraet USRDTA, CLOCK, NET_ST, NET_AP, MESH_NETWORK und FILTER_DATA (Werte vom echten
 * professionel 5e 450, aber mit erfundener MAC, IP, E-Mail und erfundenen WLAN-Daten; die Tests pruefen, dass nichts davon nach aussen geht).
 * Beantwortet GET_FILTER_DATA und GET_USRDTA, setzt SET_FILTER_PUMP und START_* um.
 * Protokoll: <ordner>/geraet_<port>.log, je Zeile "VERBINDUNG\t<User-Agent>" bzw. "EMPFANGEN\t<json>" bzw. "PONG".
 * Steuerung: <ordner>/geraet_<port>.ctl (JSON, wird laufend gelesen):
 *   modus: "" | "stumm" (kein Handshake) | "404" (HTTP 404) | "trennen" (Verbindungen sofort schliessen) | "still" (Handshake, dann nichts mehr)
 *   typ: Geraetetyp in USRDTA (Standard 4 = professionel 5e), version: Modell (Standard 76 = 450), liste: Nachrichten als JSON-Liste schicken,
 *   ignorieren: Schreibbefehle ignorieren, push: nach Aenderungen FILTER_DATA von selbst schicken, ping: Ping senden,
 *   keepalive: alle 2 s REQ_KEEP_ALIVE, stoerung: Wert fuer pumpMode | stoerung, zwei_filter: zweiter Filter im EHEIM-Netz.
 */
$port = (int)($argv[1] ?? 18902);
$dir = $argv[2] ?? sys_get_temp_dir();
$logf = "$dir/geraet_$port.log";
$ctlf = "$dir/geraet_$port.ctl";
const MAC = '02:00:00:00:00:01';
const MAC2 = '02:00:00:00:00:02';

$srv = stream_socket_server("tcp://127.0.0.1:$port", $en, $es);
if (!$srv) {
    fwrite(STDERR, "Port $port: $es\n");
    exit(1);
}
stream_set_blocking($srv, false);

$filter = ['title' => 'FILTER_DATA', 'from' => MAC, 'minFreq' => 3500, 'maxFreq' => 7100, 'maxFreqRglOff' => 7600, 'freq' => 4800, 'freqSoll' => 4800, 'dfs' => 666, 'dfsFaktor' => 1390,
    'sollStep' => 0, 'rotSpeed' => 28, 'pumpMode' => 4, 'sync' => '', 'partnerName' => '', 'filterActive' => 1, 'runTime' => 381890, 'actualTime' => 381890, 'serviceHour' => 4320,
    'pm_dfs_soll_high' => 11, 'pm_dfs_soll_low' => 1, 'pm_time_high' => 10, 'pm_time_low' => 10, 'nm_dfs_soll_day' => 10, 'nm_dfs_soll_night' => 0, 'end_time_night_mode' => 390,
    'start_time_night_mode' => 1150, 'version' => 76, 'isEheim' => 1, 'turnOffTime' => 0, 'turnTimeFeeding' => 0];
$tabelle = [400, 460, 515, 565, 610, 650, 690, 730, 770, 805, 840, 875, 910, 945, 980];

function ctl(): array
{
    global $ctlf;
    $c = is_file($ctlf) ? json_decode((string)@file_get_contents($ctlf), true) : null;
    return is_array($c) ? $c : [];
}
function protokoll(string $z): void
{
    global $logf;
    file_put_contents($logf, $z . "\n", FILE_APPEND);
}
function rahmen(string $daten, int $op = 1): string
{
    $n = strlen($daten);
    $k = chr(0x80 | $op);
    if ($n < 126) {
        $k .= chr($n);
    } elseif ($n < 65536) {
        $k .= chr(126) . pack('n', $n);
    } else {
        $k .= chr(127) . pack('NN', 0, $n);
    }
    return $k . $daten;
}
function senden($c, array $nachrichten): void
{
    $cfg = ctl();
    if (!empty($cfg['liste'])) {
        @fwrite($c, rahmen((string)json_encode($nachrichten, JSON_UNESCAPED_UNICODE)));
        return;
    }
    foreach ($nachrichten as $m) {
        @fwrite($c, rahmen((string)json_encode($m, JSON_UNESCAPED_UNICODE)));
    }
}
function usrdta(string $mac, int $typ): array
{
    return ['title' => 'USRDTA', 'from' => $mac, 'name' => 'Testfilter', 'aqName' => 'Testbecken', 'version' => $typ, 'language' => 'DE', 'timezone' => 60, 'tID' => 30, 'dst' => 1,
        'tankconfig' => 'WITHOUT_THERMO', 'power' => '16', 'netmode' => 'ST', 'host' => 'eheimdigital', 'groupID' => 0, 'meshing' => 1, 'firstStart' => 0, 'remote' => 0,
        'revision' => [1032, 1032], 'build' => ['1780398416000', '1765354627546'], 'latestAvailableRevision' => [1032, 1032, 2046, 2046], 'firmwareAvailable' => 0,
        'emailAddr' => 'nutzer@example.invalid', 'stMail' => 0, 'stMailMode' => 0, 'fstTime' => 0, 'sstTime' => 0, 'liveTime' => 3353040, 'usrName' => 'Testnutzerin', 'unit' => 0,
        'demoUse' => 0, 'sysLED' => 100, 'to' => 'USER'];
}
function filterDaten(): array
{
    global $filter;
    $c = ctl();
    $f = $filter;
    $f['version'] = (int)($c['version'] ?? 76);
    $f['pumpMode'] = $filter['pumpMode'] | (int)($c['stoerung'] ?? 0);
    $f['to'] = 'USER';
    return $f;
}
/** Frequenz passend zum Durchfluss (wie der Filter: freq * dfsFaktor * 60 / 10^6) */
function frequenzFuer(int $lh): int
{
    return (int)ceil($lh / (1390 * 60 / 1000000));
}

$clients = [];       // id => ['s' => socket, 'buf' => string, 'ws' => bool]
$naechsterKeepalive = microtime(true) + 2;
while (true) {
    $c = ctl();
    $modus = (string)($c['modus'] ?? '');
    $neu = @stream_socket_accept($srv, 0);
    if ($neu) {
        stream_set_blocking($neu, false);
        if ($modus === 'trennen') {
            fclose($neu);
        } else {
            $clients[(int)$neu] = ['s' => $neu, 'buf' => '', 'ws' => false];
        }
    }
    if ($modus === 'trennen') {
        foreach ($clients as $id => $cl) {
            @fclose($cl['s']);
            unset($clients[$id]);
        }
    }
    foreach ($clients as $id => &$cl) {
        $d = @fread($cl['s'], 65536);
        if ($d === false || ($d === '' && feof($cl['s']))) {
            @fclose($cl['s']);
            unset($clients[$id]);
            continue;
        }
        $cl['buf'] .= $d;
        if (!$cl['ws']) {
            $p = strpos($cl['buf'], "\r\n\r\n");
            if ($p === false || $modus === 'stumm') {
                continue;
            }
            $kopf = substr($cl['buf'], 0, $p);
            $cl['buf'] = substr($cl['buf'], $p + 4);
            if ($modus === '404' || !preg_match('#^GET /ws HTTP/1\.1#', $kopf)) {
                @fwrite($cl['s'], "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                @fclose($cl['s']);
                unset($clients[$id]);
                continue;
            }
            preg_match('/Sec-WebSocket-Key: (\S+)/i', $kopf, $k);
            preg_match('/User-Agent: ([^\r\n]+)/i', $kopf, $ua);
            protokoll("VERBINDUNG\t" . ($ua[1] ?? ''));
            $acc = base64_encode(sha1(($k[1] ?? '') . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            @fwrite($cl['s'], "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Accept: $acc\r\nAccept-Ranges: none\r\n\r\n");
            $cl['ws'] = true;
            if ($modus === 'still') {
                continue;
            }
            $typ = (int)($c['typ'] ?? 4);
            $erst = [usrdta(MAC, $typ),
                ['title' => 'CLOCK', 'from' => MAC, 'year' => 2026, 'month' => 12, 'day' => 7, 'hour' => 23, 'min' => 41, 'sec' => 59, 'mode' => 'DAYCL_MODE', 'valid' => 1, 'to' => 'USER'],
                ['title' => 'NET_ST', 'from' => MAC, 'dhcp' => true, 'ip' => '192.0.2.20', 'gateway' => [192, 0, 2, 1], 'subaddress' => [255, 255, 255, 0], 'stSSID' => 'TestWLANname', 'stPW' => 'Yes', 'to' => 'USER'],
                ['title' => 'NET_AP', 'from' => MAC, 'apSSID' => 'EHEIM_Testnetz', 'apPW' => 'apgeheim123', 'to' => 'USER'],
                ['title' => 'MESH_NETWORK', 'from' => MAC, 'clientList' => !empty($c['zwei_filter']) ? [MAC, MAC2] : [MAC], 'clientIPList' => ['192.0.2.20'], 'to' => 'USER']];
            if ($typ === 4) {
                $erst[] = filterDaten();
            }
            if (!empty($c['zwei_filter'])) {
                $erst[] = usrdta(MAC2, 4);
                $erst[] = ['from' => MAC2] + filterDaten();
            }
            senden($cl['s'], $erst);
            if (!empty($c['ping'])) {
                @fwrite($cl['s'], rahmen('hallo', 0x9));
            }
        }
        if ($modus === 'still') {
            $cl['buf'] = '';
            continue;
        }
        // Rahmen vom Client (maskiert)
        while (strlen($cl['buf']) >= 6) {
            $b1 = ord($cl['buf'][0]);
            $n = ord($cl['buf'][1]) & 127;
            $o = 2;
            if ($n === 126) {
                $n = unpack('n', substr($cl['buf'], 2, 2))[1];
                $o = 4;
            }
            if (strlen($cl['buf']) < $o + 4 + $n) {
                break;
            }
            $maske = substr($cl['buf'], $o, 4);
            $daten = substr($cl['buf'], $o + 4, $n);
            $cl['buf'] = (string)substr($cl['buf'], $o + 4 + $n);
            $daten = $n > 0 ? $daten ^ substr(str_repeat($maske, (int)ceil($n / 4)), 0, $n) : '';
            $op = $b1 & 15;
            if ($op === 0xA) {
                protokoll('PONG');
                continue;
            }
            if ($op === 0x8) {
                @fclose($cl['s']);
                unset($clients[$id]);
                continue 2;
            }
            if ($op !== 1) {
                continue;
            }
            protokoll("EMPFANGEN\t" . $daten);
            $m = json_decode($daten, true);
            if (!is_array($m)) {
                continue;
            }
            $t = (string)($m['title'] ?? '');
            $an = (string)($m['to'] ?? '');
            if ($t === 'GET_FILTER_DATA' && ($an === MAC || $an === MAC2)) {
                senden($cl['s'], [$an === MAC2 ? ['from' => MAC2] + filterDaten() : filterDaten()]);
                continue;
            }
            if ($t === 'GET_USRDTA') {
                senden($cl['s'], [usrdta(MAC, (int)($c['typ'] ?? 4))]);
                continue;
            }
            if ($an !== MAC || !empty($c['ignorieren'])) {
                continue;
            }
            $geaendert = true;
            switch ($t) {
                case 'SET_FILTER_PUMP':
                    $filter['filterActive'] = (int)$m['active'] === 1 ? 1 : 0;
                    $filter['turnOffTime'] = $filter['filterActive'] ? 0 : 600;
                    break;
                case 'START_FILTER_NORMAL_MODE_WITH_COMP':
                    $filter['pumpMode'] = 1;
                    $filter['sollStep'] = (int)$m['flow_rate'];
                    $filter['freq'] = frequenzFuer($tabelle[$filter['sollStep']] ?? 400);
                    break;
                case 'START_FILTER_NORMAL_MODE_WITHOUT_COMP':
                    $filter['pumpMode'] = 16;
                    $filter['freqSoll'] = (int)$m['frequency'];
                    $filter['freq'] = (int)$m['frequency'];
                    break;
                case 'START_FILTER_PULSE_MODE':
                    $filter['pumpMode'] = 8;
                    foreach (['time_high' => 'pm_time_high', 'time_low' => 'pm_time_low', 'dfs_soll_high' => 'pm_dfs_soll_high', 'dfs_soll_low' => 'pm_dfs_soll_low'] as $a => $b) {
                        $filter[$b] = (int)$m[$a];
                    }
                    $filter['freq'] = frequenzFuer($tabelle[$filter['pm_dfs_soll_high']] ?? 400);
                    break;
                case 'START_NOCTURNAL_MODE':
                    $filter['pumpMode'] = 4;
                    foreach (['dfs_soll_day' => 'nm_dfs_soll_day', 'dfs_soll_night' => 'nm_dfs_soll_night', 'end_time_night_mode' => 'end_time_night_mode', 'start_time_night_mode' => 'start_time_night_mode'] as $a => $b) {
                        $filter[$b] = (int)$m[$a];
                    }
                    $filter['sync'] = (string)$m['sync'];
                    $filter['partnerName'] = (string)$m['partnerName'];
                    $filter['freq'] = frequenzFuer($tabelle[$filter['nm_dfs_soll_day']] ?? 400);
                    break;
                default:
                    $geaendert = false;
            }
            if ($geaendert && !empty($c['push'])) {
                foreach ($clients as $andere) {
                    if ($andere['ws']) {
                        senden($andere['s'], [filterDaten()]);
                    }
                }
            }
        }
    }
    unset($cl);
    if (!empty($c['keepalive']) && microtime(true) >= $naechsterKeepalive) {
        $naechsterKeepalive = microtime(true) + 2;
        foreach ($clients as $cl) {
            if ($cl['ws']) {
                senden($cl['s'], [['title' => 'REQ_KEEP_ALIVE', 'to' => 'ALL']]);
            }
        }
    }
    usleep(20000);
}
