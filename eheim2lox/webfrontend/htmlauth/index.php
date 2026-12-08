<?php
// Weboberflaeche Eheim2Lox: Einstellungen · MQTT · Einbindung in Loxone · Filter · Test · Logdateien (ohne JavaScript, nur Formulare)
// Achtung: LBWeb::lbheader() und mqtt_connectiondetails() ueberschreiben die globale Variable $cfg -> eigene Konfiguration heisst $ecfg.

require_once 'loxberry_system.php';
require_once 'loxberry_web.php';
require_once 'loxberry_io.php';
require_once LBPBINDIR . '/lib/bootstrap.php';

session_start();
if (empty($_SESSION['ehm_token'])) {
    $_SESSION['ehm_token'] = bin2hex(random_bytes(16));
}
$token = $_SESSION['ehm_token'];

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Schalter im Stil des LoxBerry Design Systems (Checkbox mit lb-toggle); $text darf feste HTML-Auszeichnung enthalten. */
function schalter(string $name, bool $an, string $text = ''): string
{
    return '<label class="lb-toggle"><input type="checkbox" name="' . h($name) . '" value="1"' . ($an ? ' checked' : '') . '><span class="lb-toggle-slider"></span></label>'
        . ($text !== '' ? ' <span class="ehm-schalter-text">' . $text . '</span>' : '');
}

/** Wert mit Einheit oder "-". */
function wert($v, string $einheit = ''): string
{
    return $v === null || $v === '' ? '-' : h($v) . ($einheit !== '' ? ' ' . h($einheit) : '');
}

$paths = Paths::detect();
$ecfg = EheimConfig::load($paths->config);
$tab = $_GET['tab'] ?? 'einstellungen';
if (!in_array($tab, ['einstellungen', 'mqtt', 'loxone', 'filter', 'test', 'logs'], true)) {
    $tab = 'einstellungen';
}
// Meldungen der letzten Aktion (nach der Weiterleitung aus der Sitzung)
$meldungen = isset($_SESSION['ehm_meldungen']) && is_array($_SESSION['ehm_meldungen']) ? $_SESSION['ehm_meldungen'] : [];
unset($_SESSION['ehm_meldungen']);

/**
 * Nach einer Aktion auf einen Reiter weiterleiten (Post/Redirect/Get): Neuladen zeigt dann den aktuellen Stand,
 * statt das Formular noch einmal zu senden. Die Meldungen stehen bis zum nächsten Aufruf in der Sitzung.
 */
function weiterleiten(string $tab, array $meldungen): void
{
    $_SESSION['ehm_meldungen'] = $meldungen;
    session_write_close();
    header('Location: ?tab=' . rawurlencode($tab), true, 303);
    echo '<!--WEITER:' . h($tab) . '-->';
    exit;
}

/**
 * Hat der Dienst seit $start neu abgefragt? Ja, wenn er die Anforderung abgeholt hat und jeder erreichbare Filter
 * seitdem geantwortet hat (nicht erreichbare ändern ihren Stand nicht und zählen nicht).
 */
function abfrageFertig(Paths $paths, int $start): bool
{
    clearstatcache();
    if (is_file($paths->abfrageFile())) {
        return false;
    }
    $s = Util::jsonLoad($paths->statusFile());
    if ((int)($s['time'] ?? 0) <= $start) {
        return false;
    }
    foreach ((is_array($s['geraete'] ?? null) ? $s['geraete'] : []) as $g) {
        if (!empty($g['online']) && (int)($g['ts'] ?? 0) < $start) {
            return false;
        }
    }
    return true;
}

// ------------------------------------------------------------ Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        http_response_code(403);
        exit('Ungueltiges Formular-Token, Seite neu laden.');
    }
    $aktion = (string)($_POST['aktion'] ?? '');
    $meldungen = [];
    if ($aktion === 'speichern') {
        $neu = EheimConfig::fromPost($ecfg, $_POST);
        if (Util::jsonSave($paths->config, $neu)) {
            $meldungen[] = 'Einstellungen gespeichert.';
        } else {
            $meldungen[] = 'FEHLER: Einstellungen konnten nicht gespeichert werden.';
        }
        weiterleiten($tab, $meldungen);
    } elseif ($aktion === 'neustart') {
        exec(escapeshellarg(LBPBINDIR . '/stop.sh') . ' 2>&1');
        exec(escapeshellarg(LBPBINDIR . '/start.sh') . ' 2>&1');
        weiterleiten($tab, ['Dienst neu gestartet.']);
    } elseif ($aktion === 'abfragen') {
        $s = Util::jsonLoad($paths->statusFile());
        if (isset($s['time']) && time() - (int)$s['time'] <= 10) {
            $start = time();
            if (@file_put_contents($paths->abfrageFile(), (string)$start) !== false) {
                // auf die Abfrage des Dienstes warten (höchstens 8 s), dann die Werte im Reiter Filter zeigen
                $bis = microtime(true) + 8;
                $fertig = false;
                while (!$fertig && microtime(true) < $bis) {
                    usleep(250000);
                    $fertig = abfrageFertig($paths, $start);
                }
                $meldungen[] = $fertig ? 'Abfrage ausgeführt, die Werte sind aktuell.'
                    : 'Abfrage angefordert, der Dienst ist noch nicht fertig. Die Werte erscheinen nach wenigen Sekunden (Seite neu laden).';
            } else {
                $meldungen[] = 'FEHLER: Die Abfrage konnte nicht angefordert werden.';
            }
        } else {
            $meldungen[] = 'FEHLER: Der Dienst läuft nicht. Er wird vom Wächter spätestens nach einer Minute gestartet; „Dienst neu starten“ geht auch sofort.';
        }
        weiterleiten('filter', $meldungen);
    }
}

$status = Util::jsonLoad($paths->statusFile());
$alter = isset($status['time']) ? time() - (int)$status['time'] : null;
$laeuft = $alter !== null && $alter <= 10;
$basis = '?tab=';

$tabs = ['einstellungen' => 'Einstellungen', 'mqtt' => 'MQTT', 'loxone' => 'Einbindung in Loxone', 'filter' => 'Filter', 'test' => 'Test', 'logs' => 'Logdateien'];
// Menüleiste der LoxBerry-Oberfläche: $navbar muss vor lbheader() definiert sein
$navbar = [];
$nr = 10;
foreach ($tabs as $k => $t) {
    $navbar[$nr] = ['Name' => $t, 'URL' => $basis . $k] + ($tab === $k ? ['active' => true] : []);
    $nr += 10;
}
// UDP-Port des Gateways für Befehle aus Loxone (einstellbar, steht in den MQTT-Verbindungsdaten)
$udp = GatewayInfo::udpPort(function_exists('mqtt_connectiondetails') ? mqtt_connectiondetails() : null, GatewayInfo::general());

// 4. Parameter true: LoxBerry Design System (lb-*-Klassen) statt jQuery Mobile
LBWeb::lbheader('Eheim2Lox ' . AppVersion::CURRENT, '', '', true);
?>
<style>
 .ehm pre { background:var(--lb-gray-100,#f4f4f4); color:var(--lb-text,#222); padding:8px; overflow:auto; max-height:420px; border-radius:var(--lb-radius-sm,4px); }
 .ehm .ok { color:var(--lb-success,#2a8a2a); font-weight:bold; } .ehm .fehler { color:var(--lb-danger,#c0392b); font-weight:bold; }
 .ehm .hinweis { color:var(--lb-text-muted,#666); font-size:90%; }
 .ehm .lb-card { margin:12px 0; padding:4px 16px 12px 16px; }
 .ehm .ehm-opt { margin:6px 0; display:flex; align-items:flex-start; gap:8px; }
 .ehm .ehm-opt .lb-toggle { flex:none; }
 .ehm .lb-table td .lb-input { width:auto; max-width:100%; }
 .ehm .ehm-schmal { width:90px !important; } .ehm .ehm-mittel { width:200px !important; }
 .ehm .ehm-balken { display:inline-block; width:160px; height:10px; background:var(--lb-gray-100,#eee); border-radius:5px; vertical-align:middle; margin-right:8px; overflow:hidden; }
 .ehm .ehm-balken span { display:block; height:100%; background:#2f8fb0; }
 .ehm .ehm-aktiv { font-weight:bold; }
</style>
<div class="lb-content ehm">
<?php foreach ($meldungen as $m) { echo '<div class="lb-callout' . (str_starts_with($m, 'FEHLER') ? ' lb-callout-warning' : '') . '"><span class="' . (str_starts_with($m, 'FEHLER') ? 'fehler' : 'ok') . '">' . h($m) . '</span></div>'; } ?>

<?php if ($tab === 'einstellungen') {
    $problem = EheimConfig::problem($ecfg);
    $zeilen = $ecfg['geraete'];
    while (count($zeilen) < EheimConfig::MAX_GERAETE) {
        $zeilen[] = ['name' => '', 'host' => '', 'aktiv' => false];
    }
    ?>
<form method="post" action="<?= $basis ?>einstellungen">
<input type="hidden" name="token" value="<?= h($token) ?>">

<?php if ($problem !== '') { ?><div class="lb-callout lb-callout-warning"><span class="fehler"><?= h($problem) ?></span></div><?php } ?>

<div class="lb-card">
<h3>Filter</h3>
<div class="lb-table-scroll"><table class="lb-table">
<tr><th>Aktiv</th><th>Name (im Topic)</th><th>Adresse (IP oder Hostname)</th></tr>
<?php foreach ($zeilen as $i => $g) { ?>
<tr><td><?= schalter('geraete[' . $i . '][aktiv]', !empty($g['aktiv'])) ?></td>
<td><input class="lb-input ehm-mittel" type="text" name="geraete[<?= $i ?>][name]" value="<?= h($g['name']) ?>" maxlength="32" placeholder="<?= $i === 0 ? 'filter' : '' ?>"></td>
<td><input class="lb-input ehm-mittel" type="text" name="geraete[<?= $i ?>][host]" value="<?= h($g['host']) ?>" maxlength="100" placeholder="<?= $i === 0 ? '192.0.2.10' : '' ?>"></td></tr>
<?php } ?>
</table></div>
<p class="hinweis">Bis zu <?= EheimConfig::MAX_GERAETE ?> Außenfilter EHEIM professionel 5e (350, 450, 600T, 700) im WLAN. Die Adresse steht in der EHEIM-Oberfläche unter den Netzwerkeinstellungen bzw. im Router; am besten im Router eine feste IP vergeben.
Der Name erscheint in den Topics (<code>eheim/&lt;name&gt;/…</code>): nur a–z, 0–9, _ und -, nicht „befehl“ oder „status“. Eine leere Zeile wird nicht gespeichert; für einen neuen Filter den Schalter „Aktiv“ einschalten.
Der Filter hat keine Anmeldung; das Plugin spricht ihn im eigenen Netz an (WebSocket wie seine eigene Weboberfläche), nicht über eine Cloud.
Hängen mehrere EHEIM-Geräte im EHEIM-Netz zusammen, die Adresse des Filters selbst eintragen.</p>
<div class="lb-form-row"><label class="lb-form-label" for="intervall">Abfragen alle … Sekunden (<?= EheimConfig::INTERVALL_MIN ?>–<?= EheimConfig::INTERVALL_MAX ?>)</label>
<div class="lb-form-field"><input class="lb-input ehm-schmal" type="number" id="intervall" name="intervall" min="<?= EheimConfig::INTERVALL_MIN ?>" max="<?= EheimConfig::INTERVALL_MAX ?>" value="<?= (int)$ecfg['intervall'] ?>"></div></div>
</div>

<div class="lb-card">
<h3>Befehle aus Loxone</h3>
<div class="ehm-opt"><?= schalter('befehle', !empty($ecfg['befehle']), 'Befehle freigeben (<code>pumpe</code>, <code>modus</code>, Durchfluss und Zeiten der Betriebsarten)') ?></div>
<p class="hinweis">Ab Werk gesperrt. Befehle ändern die Einstellungen im Filter wie seine eigene Weboberfläche; sie bleiben dort gespeichert.
Eine Einstellung einer Betriebsart schaltet den Filter in diese Betriebsart (z. B. <code>bio_tag</code> auf Bio).
<code>pumpe 0</code> ist die Wartungspause des Filters: er läuft danach von selbst wieder an.</p>
</div>

<p><button class="lb-btn lb-btn-primary" type="submit" name="aktion" value="speichern">Speichern</button></p>
</form>

<?php } elseif ($tab === 'mqtt') {
    $own = EheimConfig::ownBroker($ecfg);
    $d = $own !== null ? ['brokerhost' => $own[0], 'brokerport' => $own[1]] : (function_exists('mqtt_connectiondetails') ? mqtt_connectiondetails() : []);
    $gw = GatewayInfo::subscription('eheim/#', GatewayInfo::general());
    ?>
<h3>MQTT</h3>
<div class="lb-table-scroll"><table class="lb-table">
<tr><th><?= $own !== null ? 'Broker (eigener, aus den Plugin-Einstellungen)' : 'Broker (aus der LoxBerry-Konfiguration)' ?></th><td><?= h(($d['brokerhost'] ?? '?') . ':' . ($d['brokerport'] ?? '?')) ?></td></tr>
<tr><th>Gateway-Abo</th><td><?= GatewayInfo::feldHtml($gw, 'eheim/#') ?></td></tr>
<tr><th>Dienst</th><td><?= $laeuft ? '<span class="ok">läuft</span> (Version ' . h($status['version'] ?? '?') . ')' : '<span class="fehler">läuft nicht</span> (der Wächter startet ihn spätestens nach einer Minute)' ?></td></tr>
<tr><th>Broker-Verbindung des Dienstes</th><td><?= !empty($status['mqtt']) ? '<span class="ok">verbunden</span>' : '<span class="fehler">getrennt</span> ' . h($status['mqtt_error'] ?? '') ?></td></tr>
<tr><th>status/ok</th><td><?= isset($status['ok']) ? (int)$status['ok'] : '-' ?></td></tr>
<tr><th>status/zaehler</th><td><?= isset($status['zaehler']) ? (int)$status['zaehler'] : '-' ?></td></tr>
<tr><th>status/ts</th><td><?= !empty($status['ts']) ? h(date('d.m.Y H:i:s', (int)$status['ts'])) : '-' ?></td></tr>
</table></div>
<form method="post" action="<?= $basis ?>mqtt">
<input type="hidden" name="token" value="<?= h($token) ?>">
<h3>MQTT-Broker</h3>
<?php $mq = $ecfg['mqtt']; ?>
<div class="ehm-opt"><?= schalter('mqtt[eigener_broker]', !empty($mq['eigener_broker']), 'Eigenen MQTT-Broker verwenden (statt dem Broker des LoxBerry)') ?></div>
<div class="lb-table-scroll"><table class="lb-table">
<tr><th>Host/IP</th><td><input class="lb-input" type="text" name="mqtt[host]" value="<?= h($mq['host']) ?>"></td>
<th>Port</th><td><input class="lb-input ehm-schmal" type="number" name="mqtt[port]" value="<?= (int)$mq['port'] ?>"></td></tr>
<tr><th>Benutzer</th><td><input class="lb-input ehm-mittel" type="text" name="mqtt[benutzer]" value="<?= h($mq['benutzer']) ?>" autocomplete="off"></td>
<th>Passwort</th><td><input class="lb-input ehm-mittel" type="password" name="mqtt[passwort]" value="" autocomplete="new-password" placeholder="<?= $mq['passwort'] !== '' ? '(gesetzt)' : '' ?>"></td></tr>
</table></div>
<p class="hinweis">Ohne Haken verwendet das Plugin den MQTT-Broker aus der LoxBerry-Konfiguration (empfohlen, Zugangsdaten verwaltet LoxBerry). Mit eigenem Broker erreichen die Werte den Miniserver nur, wenn das MQTT-Gateway diesen Broker abonniert. Ein leeres Passwortfeld behält das gespeicherte Passwort.</p>
<p><button class="lb-btn lb-btn-primary" type="submit" name="aktion" value="speichern">Speichern</button></p>
</form>

<?php } elseif ($tab === 'loxone') {
    $namen = array_column(EheimConfig::aktiveGeraete($ecfg), 'name') ?: ['filter'];
    $n1 = $namen[0];
    // [Topic (relativ zu eheim/<name>/), Einheit, Bedeutung]
    $werte = [
        ['online', '0/1', '1 = Filter antwortet (0 erst nach zwei Fehlschlägen in Folge)'],
        ['pumpe', '0/1', '1 = Pumpe läuft, 0 = Wartungspause'],
        ['pause_rest', 's', 'Restzeit der Wartungspause, danach läuft der Filter von selbst wieder an'],
        ['modus', '0–4', 'Betriebsart: 1 Konstant, 2 Bio (Tag/Nacht), 3 Puls, 4 Manuell, 0 unbekannt'],
        ['modus_text', 'Text', 'Betriebsart als Text'],
        ['durchfluss', 'l/h', 'aktueller Durchfluss (wie die EHEIM-Oberfläche ihn berechnet; 0 in der Pause)'],
        ['frequenz', 'Hz', 'aktuelle Frequenz der Pumpe'],
        ['drehzahl', '%', 'Frequenz bezogen auf die höchste Stufe'],
        ['verschmutzung', '%', 'Verschmutzung laut Filter (5–100, steigt bis zur nächsten Reinigung)'],
        ['service_h', 'h', 'Stunden bis zur nächsten Reinigung (zählt von 4320 herunter)'],
        ['laufzeit_h', 'h', 'Betriebsstunden laut Zähler des Filters (zählt nicht ab Kauf, der Filter setzt ihn selbst zurück)'],
        ['stoerung', '0–9', 'Störung: 0 keine, 1 Rotor blockiert, 2 Luft im Filter, 3 Temperatur zu hoch, 9 andere'],
        ['stoerung_text', 'Text', 'Störung als Text'],
        ['kalibrierung', '0/1', '1 = Filter kalibriert gerade'],
        ['fuetterpause_rest', 's', 'Restzeit der Pause nach dem Füttern (mit autofeeder+)'],
        ['konstant', 'l/h', 'Sollwert der laufenden Betriebsart als Durchfluss (der Filter speichert für Konstant keinen eigenen Wert; nur bei Betriebsart 1 ist das der Konstant-Wert)'],
        ['manuell_stufe', '1–15', 'Sollfrequenz der laufenden Betriebsart als Stufe (nächstliegende; nur bei Betriebsart 4 ist das die Manuell-Stufe)'],
        ['bio_tag', 'l/h', 'Bio: Durchfluss am Tag'],
        ['bio_nacht', 'l/h', 'Bio: Durchfluss in der Nacht'],
        ['bio_tagesbeginn', 'min', 'Bio: Beginn des Tages in Minuten seit Mitternacht'],
        ['bio_nachtbeginn', 'min', 'Bio: Beginn der Nacht in Minuten seit Mitternacht'],
        ['puls_hoch', 'l/h', 'Puls: hoher Durchfluss'],
        ['puls_tief', 'l/h', 'Puls: niedriger Durchfluss'],
        ['puls_zeit_hoch', 's', 'Puls: Dauer des hohen Durchflusses'],
        ['puls_zeit_tief', 's', 'Puls: Dauer des niedrigen Durchflusses'],
        ['modell', 'Text', 'Modell, z. B. professionel 5e 450'],
        ['firmware', 'Text', 'Firmware des Filters'],
        ['update', '0/1', '1 = neue Firmware verfügbar'],
    ];
    ?>
<h3>Einbindung in Loxone</h3>
<p>Der Eingangsname ist das Topic mit _ statt /. Die Werte kommen über das MQTT-Gateway (Abo eheim/#) als virtuelle Eingänge, z. B. <code>eheim_<?= h($n1) ?>_durchfluss</code>.
Zahlen sind reine Zahlen mit Punkt, Zustände 0/1. Gesendet werden nur Änderungen und alle 5 Minuten alle Werte.
Durchflüsse in l/h; ist der Filter auf US-Einheiten gestellt, in gal/h.</p>
<div class="lb-table-scroll"><table class="lb-table">
<tr><th>Topic</th><th>Eingangsname</th><th>Einheit</th><th>Bedeutung</th><th>retained</th></tr>
<?php
foreach ($namen as $n) {
    foreach ($werte as $w) {
        $topic = 'eheim/' . $n . '/' . $w[0];
        echo '<tr><td>' . h($topic) . '</td><td>' . h(str_replace('/', '_', $topic)) . '</td><td>' . h($w[1]) . '</td><td>' . h($w[2]) . '</td><td>nein</td></tr>';
    }
}
foreach ([['eheim/status/ok', '0/1', 'Alle Filter erreichbar und Einstellungen vollständig (No Cache)'], ['eheim/status/zaehler', '0–999', 'Lebenszeichen, zählt alle 10 s (No Cache)'],
    ['eheim/status/ts', 's', 'Unix-Zeitstempel des letzten Lebenszeichens']] as $w) {
    echo '<tr><td>' . h($w[0]) . '</td><td>' . h(str_replace('/', '_', $w[0])) . '</td><td>' . h($w[1]) . '</td><td>' . h($w[2]) . '</td><td>nein</td></tr>';
}
?>
</table></div>
<p class="hinweis">Beim Absturz des Dienstes setzt der Broker eheim/status/ok per Letzter-Wille-Nachricht auf 0. Ist ein Filter nicht erreichbar, bleiben seine letzten Werte stehen; <code>…/online</code> und <code>status/ok</code> werden 0.</p>

<h3>Befehle aus Loxone</h3>
<p>Befehle: <?= !empty($ecfg['befehle']) ? '<span class="ok">freigegeben</span>' : '<span class="fehler">gesperrt</span>' ?> (im Reiter „Einstellungen“).
Virtueller Ausgang: Adresse <code>/dev/udp/&lt;LoxBerry-IP&gt;/<?= (int)$udp ?></code>, Befehl bei EIN z. B. <code>publish eheim/befehl/<?= h($n1) ?>/pumpe 1</code>, bei AUS <code>publish eheim/befehl/<?= h($n1) ?>/pumpe 0</code>
(ohne HTTP-Header/Body, Trennzeichen leer); für Werte <code>publish eheim/befehl/<?= h($n1) ?>/konstant &lt;v&gt;</code>. Die Quittung steht unter <code>eheim/befehl/&lt;filter&gt;/&lt;befehl&gt;/quittung</code>:
<code>angenommen</code>, dann <code>ausgefuehrt</code> oder <code>abgelehnt: &lt;grund&gt;</code> (nie retained).</p>
<div class="lb-table-scroll"><table class="lb-table">
<tr><th>Topic</th><th>Wert</th><th>Wirkung</th></tr>
<?php
$wertText = ['pumpe' => '0 / 1', 'modus' => '1–4', 'konstant' => 'l/h', 'manuell' => '1–15', 'bio_tag' => 'l/h', 'bio_nacht' => 'l/h', 'bio_tagesbeginn' => 'HH:MM oder 0–1439',
    'bio_nachtbeginn' => 'HH:MM oder 0–1439', 'puls_hoch' => 'l/h', 'puls_tief' => 'l/h', 'puls_zeit_hoch' => '10–300 s', 'puls_zeit_tief' => '10–300 s'];
foreach (EheimBefehle::LISTE as $b => $text) {
    echo '<tr><td>' . h('eheim/befehl/' . $n1 . '/' . $b) . '</td><td>' . h($wertText[$b] ?? '') . '</td><td>' . h($text) . '</td></tr>';
}
?>
</table></div>
<p class="hinweis">Durchflüsse wählt der Filter in 15 festen Stufen (beim 450 z. B. 400 bis 980 l/h); das Plugin nimmt die nächstliegende. Jeder Befehl wird erst quittiert, wenn der Filter den neuen Wert meldet.
Je Filter und Befehl wartet höchstens einer; ein neuerer gleichen Namens ersetzt einen noch wartenden (gut für Regler).</p>

<?php } elseif ($tab === 'filter') {
    $geraete = is_array($status['geraete'] ?? null) ? $status['geraete'] : [];
    ?>
<h3>Filter</h3>
<form method="post" action="<?= $basis ?>filter">
<input type="hidden" name="token" value="<?= h($token) ?>">
<p><button class="lb-btn lb-btn-primary" type="submit" name="aktion" value="abfragen">Jetzt abfragen</button></p>
</form>
<?php
if (!$laeuft) {
    echo '<p class="fehler">Der Dienst läuft nicht (der Wächter startet ihn spätestens nach einer Minute).</p>';
} elseif (!$geraete) {
    echo '<p>' . (($status['fehler'] ?? '') !== '' ? '<span class="fehler">' . h($status['fehler']) . '</span>' : 'Noch kein Filter eingetragen.') . '</p>';
}
foreach ($geraete as $name => $g) {
    $f = is_array($g['filter'] ?? null) ? $g['filter'] : null;
    $info = is_array($g['info'] ?? null) ? $g['info'] : null;
    echo '<div class="lb-card"><h3>' . h($name) . '</h3>';
    echo '<p class="hinweis">' . (!empty($g['online']) ? '<span class="ok">erreichbar</span>' : (!empty($g['abgefragt']) ? '<span class="fehler">nicht erreichbar: ' . h($g['fehler'] ?? '') . '</span>' : 'noch nicht abgefragt'))
        . ' · Stand: ' . (!empty($g['ts']) ? h(date('d.m.Y H:i:s', (int)$g['ts'])) : '-')
        . ($f !== null ? ' · ' . h($f['modell']) : '')
        . ($info !== null ? ' („' . h($info['name']) . '“' . ($info['aquarium'] !== '' ? ', Aquarium „' . h($info['aquarium']) . '“' : '') . '), Firmware ' . h($info['firmware']) . ($info['update'] ? ' (Update verfügbar)' : '') : '') . '</p>';
    if ($f === null) {
        echo '</div>';
        continue;
    }
    $e = (int)$f['einheit'] === 1 ? 'gal/h' : 'l/h';
    $modus = (int)$f['modus'];
    $zeile = function (string $titel, string $inhalt, bool $aktiv = false): void {
        echo '<tr' . ($aktiv ? ' class="ehm-aktiv"' : '') . '><th>' . h($titel) . '</th><td>' . $inhalt . '</td></tr>';
    };
    echo '<div class="lb-table-scroll"><table class="lb-table">';
    $zeile('Pumpe', $f['pumpe'] ? '<span class="ok">läuft</span>' : '<span class="fehler">Wartungspause</span>' . ($f['pause_rest'] > 0 ? ', läuft in ' . (int)ceil($f['pause_rest'] / 60) . ' min wieder an' : ''));
    if ($f['stoerung'] !== 0) {
        $zeile('Störung', '<span class="fehler">' . h(EheimProtokoll::STOERUNG_TEXT[$f['stoerung']] ?? 'Störung') . '</span>');
    }
    $zeile('Betriebsart', h(EheimProtokoll::MODUS_TEXT[$modus] ?? 'unbekannt') . ($f['kalibrierung'] ? ' (kalibriert gerade)' : ''));
    $zeile('Durchfluss', wert($f['durchfluss'], $e) . ' · ' . wert($f['frequenz'], 'Hz') . ' · ' . wert($f['drehzahl'], '%'));
    $zeile('Verschmutzung', '<span class="ehm-balken"><span style="width:' . (int)$f['verschmutzung'] . '%"></span></span>' . wert($f['verschmutzung'], '%')
        . ' · Reinigung in ' . wert($f['service_h'], 'h') . ' · Betriebsstunden ' . wert($f['laufzeit_h'], 'h'));
    // Konstant und Manuell haben im Filter keinen eigenen gespeicherten Wert: er meldet nur die Sollstufe der laufenden Betriebsart
    $zeile('Konstant', $modus === EheimProtokoll::MODUS_KONSTANT ? wert($f['konstant'], $e) : '–', $modus === EheimProtokoll::MODUS_KONSTANT);
    $zeile('Bio', 'Tag ' . wert($f['bio_tag'], $e) . ' ab ' . ($f['bio_tagesbeginn'] !== null ? h(EheimProtokoll::hhmm((int)$f['bio_tagesbeginn'])) . ' Uhr' : '-')
        . ' · Nacht ' . wert($f['bio_nacht'], $e) . ' ab ' . ($f['bio_nachtbeginn'] !== null ? h(EheimProtokoll::hhmm((int)$f['bio_nachtbeginn'])) . ' Uhr' : '-'), $modus === EheimProtokoll::MODUS_BIO);
    $zeile('Puls', 'hoch ' . wert($f['puls_hoch'], $e) . ' für ' . wert($f['puls_zeit_hoch'], 's') . ' · tief ' . wert($f['puls_tief'], $e) . ' für ' . wert($f['puls_zeit_tief'], 's'), $modus === EheimProtokoll::MODUS_PULS);
    $zeile('Manuell', $modus === EheimProtokoll::MODUS_MANUELL ? 'Stufe ' . wert($f['manuell_stufe']) : '–', $modus === EheimProtokoll::MODUS_MANUELL);
    echo '</table></div>';
    echo '</div>';
}
?>
<p class="hinweis">Fett: die aktive Betriebsart.</p>

<?php } elseif ($tab === 'test') { ?>
<h3>Test</h3>
<form method="post" action="<?= $basis ?>test">
<input type="hidden" name="token" value="<?= h($token) ?>">
<button class="lb-btn lb-btn-primary" type="submit" name="aktion" value="selbst">Selbstprüfung</button>
<button class="lb-btn" type="submit" name="aktion" value="abfragen">Jetzt abfragen (Dienst)</button>
<button class="lb-btn lb-btn-danger" type="submit" name="aktion" value="neustart">Dienst neu starten</button>
</form>
<?php
    $a = (string)($_POST['aktion'] ?? '');
    if ($a === 'selbst') {
        $zeile = function (string $name, bool $ok, string $text): void {
            echo '<tr><td>' . h($name) . '</td><td class="' . ($ok ? 'ok' : 'fehler') . '">' . ($ok ? 'OK' : 'Fehler') . '</td><td>' . h($text) . '</td></tr>';
        };
        echo '<div class="lb-table-scroll"><table class="lb-table"><tr><th>Prüfung</th><th>Ergebnis</th><th>Details</th></tr>';
        $problem = EheimConfig::problem($ecfg);
        $aktive = EheimConfig::aktiveGeraete($ecfg);
        $zeile('Einstellungen', $problem === '', $problem === '' ? count($aktive) . ' Filter, Abfrage alle ' . $ecfg['intervall'] . ' s' : $problem);
        $zeile('PHP', PHP_VERSION_ID >= 70400 && function_exists('json_decode'), 'PHP ' . PHP_VERSION . ', json ' . (function_exists('json_decode') ? 'vorhanden' : 'fehlt'));
        // je Filter eine echte Abfrage (nur lesend: verbinden, Daten abwarten, trennen)
        $tlog = new Logger(null, 'Test', 'Test', true);
        foreach ($aktive as $g) {
            $ger = new EheimGeraet($g['name'], $g['host'], $tlog);
            $okg = $ger->lesenEinmal();
            $f = $ger->filter;
            $zeile('Filter ' . $g['name'], $okg, $okg && $f !== null
                ? 'erreichbar, ' . $f['modell'] . ', ' . (EheimProtokoll::MODUS_TEXT[$f['modus']] ?? 'unbekannt') . ', ' . $f['durchfluss'] . ' ' . ((int)$f['einheit'] === 1 ? 'gal/h' : 'l/h')
                    . ($ger->info !== null ? ', Firmware ' . $ger->info['firmware'] : '')
                : $ger->fehler);
        }
        $own = EheimConfig::ownBroker($ecfg);
        $d = $own !== null ? ['brokerhost' => $own[0], 'brokerport' => $own[1], 'brokeruser' => $own[2], 'brokerpass' => $own[3]] : (function_exists('mqtt_connectiondetails') ? mqtt_connectiondetails() : []);
        $mq = new MqttClient((string)($d['brokerhost'] ?? 'localhost'), (int)($d['brokerport'] ?? 1883), (string)($d['brokeruser'] ?? ''), (string)($d['brokerpass'] ?? ''), 'eheim_test_' . $paths->folder, 'eheim/status/test');
        $okm = $mq->connect();
        $zeile('Broker', $okm, $okm ? 'Verbindung möglich' : $mq->lastError());
        $mq->close();
        $gw = GatewayInfo::subscription('eheim/#', GatewayInfo::general());
        $zeile('Gateway-Abo', $gw['state'] === 'ok', $gw['text']);
        $zeile('Dienst', $laeuft, $laeuft ? 'läuft, letzte Statusmeldung vor ' . $alter . ' s' : 'keine aktuelle Statusmeldung');
        echo '</table></div>';
    }
} elseif ($tab === 'logs') {
    echo '<h3>Logdateien</h3>';
    $dateien = glob(LBPLOGDIR . '/*.log') ?: [];
    if (!$dateien) {
        echo '<p>Noch keine Logdatei vorhanden.</p>';
    }
    foreach ($dateien as $f) {
        $size = (int)filesize($f);
        $text = (string)@file_get_contents($f, false, null, max(0, $size - 20000));   // nur das Ende lesen
        $zeilen = array_slice(explode("\n", $text), -200);
        // Beim allerersten Start meldet die LoxBerry-Logbibliothek, dass die neue Logdatei noch nicht in ihrer Datenbank steht. Harmlos, nicht anzeigen.
        $zeilen = array_filter($zeilen, function ($z) {
            return !str_contains($z, 'log_db_queryid: Could not find database entry');
        });
        echo '<h4>' . h(basename($f)) . ' (letzte Zeilen)</h4><pre>' . h(implode("\n", $zeilen)) . '</pre>';
    }
}
?>
</div>
<?php LBWeb::lbfooter(); ?>
