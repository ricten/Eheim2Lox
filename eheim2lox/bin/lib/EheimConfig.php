<?php
/**
 * Konfiguration des Plugins (eheim.json, Rechte 0600).
 * Enthaelt nur das Passwort eines eigenen MQTT-Brokers als Geheimnis: nie anzeigen, nie loggen, nie per MQTT senden.
 * Der Filter selbst hat keine Anmeldung (lokaler WebSocket ohne Passwort).
 */
final class EheimConfig
{
    public const MAX_GERAETE = 4;
    public const INTERVALL_MIN = 5;        // Sekunden; die Weboberflaeche des Filters fragt aehnlich oft
    public const INTERVALL_MAX = 300;
    public const INTERVALL_STD = 10;
    /** Diese Namen kann ein Filter nicht tragen (sie sind Teile anderer Topics). */
    public const RESERVIERT = ['befehl', 'status'];

    public static function defaults(): array
    {
        return [
            'geraete' => [],                     // Liste aus ['name' => ..., 'host' => ..., 'aktiv' => bool]
            'intervall' => self::INTERVALL_STD,  // Sekunden
            'befehle' => false,                  // Befehle aus Loxone (ab Werk gesperrt)
            'mqtt' => ['eigener_broker' => false, 'host' => '', 'port' => 1883, 'benutzer' => '', 'passwort' => ''],
        ];
    }

    /** Name fuer Topics: nur a-z 0-9 _ -, hoechstens 32 Zeichen. */
    public static function cleanName($s): string
    {
        return substr(Util::name((string)$s), 0, 32);
    }

    /** Adresse des Filters: IP oder Hostname, optional mit :Port; "http://", "ws://" und "/" am Ende werden entfernt. */
    public static function cleanHost($s): string
    {
        $s = trim((string)$s);
        $s = (string)preg_replace('#^(https?|wss?)://#i', '', $s);
        $s = (string)preg_replace('#/(ws)?$#i', '', $s);
        return preg_match('/^[A-Za-z0-9.-]{1,253}(:[0-9]{1,5})?$/', $s) ? $s : '';
    }

    private static function bereich($v, int $min, int $max, int $std): int
    {
        if (!is_numeric($v)) {
            return $std;
        }
        return max($min, min($max, (int)$v));
    }

    private static function geraeteListe($liste): array
    {
        $out = [];
        foreach (is_array($liste) ? $liste : [] as $g) {
            if (!is_array($g)) {
                continue;
            }
            $name = self::cleanName($g['name'] ?? '');
            $host = self::cleanHost($g['host'] ?? '');
            if ($name === '' && $host === '') {
                continue;                       // leere Zeile
            }
            $out[] = ['name' => $name, 'host' => $host, 'aktiv' => !empty($g['aktiv'])];
            if (count($out) >= self::MAX_GERAETE) {
                break;
            }
        }
        return $out;
    }

    public static function load(string $file): array
    {
        $def = self::defaults();
        $c = Util::jsonLoad($file);
        $out = array_merge($def, $c);
        $out['geraete'] = self::geraeteListe($out['geraete']);
        $out['intervall'] = self::bereich($out['intervall'], getenv('EHM_DEV_DIR') ? 1 : self::INTERVALL_MIN, self::INTERVALL_MAX, self::INTERVALL_STD);
        $out['befehle'] = !empty($out['befehle']);
        $out['mqtt'] = array_merge($def['mqtt'], is_array($c['mqtt'] ?? null) ? $c['mqtt'] : []);
        return $out;
    }

    /** Eingaben der Weboberflaeche pruefen und mit der bisherigen Konfiguration zusammenfuehren. */
    public static function fromPost(array $old, array $post): array
    {
        $new = $old;
        // Jeder Reiter sendet nur seine Abschnitte; fehlende bleiben unveraendert.
        if (isset($post['intervall'])) {
            $new['geraete'] = self::geraeteListe($post['geraete'] ?? []);
            $new['intervall'] = self::bereich($post['intervall'], getenv('EHM_DEV_DIR') ? 1 : self::INTERVALL_MIN, self::INTERVALL_MAX, self::INTERVALL_STD);
            $new['befehle'] = !empty($post['befehle']);
        }
        if (is_array($post['mqtt'] ?? null)) {
            $m = $post['mqtt'];
            $mpw = (string)($m['passwort'] ?? '');
            $new['mqtt'] = [
                'eigener_broker' => !empty($m['eigener_broker']),
                'host' => (string)preg_replace('/[^A-Za-z0-9_.:-]/', '', trim((string)($m['host'] ?? ''))),
                'port' => max(1, min(65535, (int)($m['port'] ?? 1883))),
                'benutzer' => trim((string)($m['benutzer'] ?? '')),
                'passwort' => $mpw !== '' ? $mpw : (string)$old['mqtt']['passwort'],
            ];
        }
        return $new;
    }

    /**
     * Filter, die abgefragt werden: aktiv, mit Name und Adresse, Name nicht reserviert und nicht doppelt (das erste gewinnt).
     * @return list<array{name:string,host:string}>
     */
    public static function aktiveGeraete(array $cfg): array
    {
        $out = [];
        $namen = [];
        foreach ($cfg['geraete'] as $g) {
            if (empty($g['aktiv']) || $g['name'] === '' || $g['host'] === '' || in_array($g['name'], self::RESERVIERT, true) || isset($namen[$g['name']])) {
                continue;
            }
            $namen[$g['name']] = true;
            $out[] = ['name' => $g['name'], 'host' => $g['host']];
        }
        return $out;
    }

    /**
     * Eigener MQTT-Broker aus der Konfiguration (statt dem LoxBerry-Broker).
     * @return array{0:string,1:int,2:string,3:string}|null  [host, port, user, pass]; null = LoxBerry-Broker verwenden
     */
    public static function ownBroker(array $cfg): ?array
    {
        $m = $cfg['mqtt'];
        if (empty($m['eigener_broker']) || trim((string)$m['host']) === '') {
            return null;
        }
        return [trim((string)$m['host']), (int)$m['port'] > 0 ? (int)$m['port'] : 1883, (string)$m['benutzer'], (string)$m['passwort']];
    }

    /** Alle Geheimnisse der Konfiguration (fuer die Maskierung im Log). @return list<string> */
    public static function secrets(array $cfg): array
    {
        return array_values(array_filter([(string)$cfg['mqtt']['passwort']], function ($x) {
            return strlen($x) >= 4;
        }));
    }

    /** Pruefung der Einstellungen: Text des Problems oder leer. */
    public static function problem(array $cfg): string
    {
        $namen = [];
        foreach ($cfg['geraete'] as $i => $g) {
            $nr = 'Filter ' . ($i + 1);
            if ($g['name'] === '') {
                return $nr . ': Name fehlt (nur a–z, 0–9, _ und -).';
            }
            if ($g['host'] === '') {
                return $nr . ' (' . $g['name'] . '): Adresse fehlt oder ist ungültig.';
            }
            if (in_array($g['name'], self::RESERVIERT, true)) {
                return $nr . ': Der Name „' . $g['name'] . '“ ist nicht erlaubt (Teil anderer Topics).';
            }
            if (isset($namen[$g['name']])) {
                return $nr . ': Der Name „' . $g['name'] . '“ ist doppelt.';
            }
            $namen[$g['name']] = true;
        }
        if (!self::aktiveGeraete($cfg)) {
            return 'Kein Filter eingetragen und aktiviert.';
        }
        return '';
    }
}
