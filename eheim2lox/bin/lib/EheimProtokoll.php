<?php
/**
 * Nachrichten der Filtersteuerung EHEIM Digital (WebSocket, JSON) zerlegen und bauen. Reine Funktionen, kein Netzzugriff.
 *
 * Abgeleitet aus der Weboberflaeche des Filters selbst (lib/allJSFiles.js: setFilterParam, sendStartFilter*, getDSTTable*, getFrqTable)
 * und am echten professionel 5e 450 gelesen; deckt sich mit autinerd/eheimdigital (MIT). Kein Code uebernommen.
 *
 * Datenschutz: USRDTA enthaelt die E-Mail-Adresse des Kontos, NET_ST den WLAN-Namen, NET_AP das Passwort des eigenen
 * Access Points, MESH_NETWORK die IP-Adressen. Davon wird nichts uebernommen (geraet() liefert nur unkritische Felder).
 */
final class EheimProtokoll
{
    public const TYP_FILTER = 4;               // USRDTA.version: professionel 5e

    /** Betriebsarten im Plugin (Topic modus) und ihr Code im Filter (pumpMode & 255). */
    public const MODUS_KONSTANT = 1;
    public const MODUS_BIO = 2;
    public const MODUS_PULS = 3;
    public const MODUS_MANUELL = 4;
    public const MODUS_TEXT = [0 => 'unbekannt', 1 => 'Konstant', 2 => 'Bio', 3 => 'Puls', 4 => 'Manuell'];
    private const PM_NORMAL = 1;               // konstanter Durchfluss
    private const PM_NACHT = 4;                // Bio (Tag/Nacht)
    private const PM_PULS = 8;
    private const PM_EXTERNAL = 16;            // manuell (feste Drehzahl)

    /** Stoerungen (pumpMode & 0x0F00) wie in der Weboberflaeche des Filters. */
    public const STOERUNG_TEXT = [0 => 'keine', 1 => 'Rotor blockiert', 2 => 'Luft im Filter', 3 => 'Temperatur zu hoch', 9 => 'Störung'];

    /** Durchfluss je Stufe 0..14 in l/h bzw. gal/h, nach Modell (FILTER_DATA.version). */
    private const DURCHFLUSS_METRISCH = [
        74 => [400, 440, 480, 515, 550, 585, 620, 650, 680, 710, 740, 770, 800, 830, 860],
        76 => [400, 460, 515, 565, 610, 650, 690, 730, 770, 805, 840, 875, 910, 945, 980],
        78 => [400, 470, 540, 600, 650, 700, 745, 785, 825, 865, 905, 945, 985, 1025, 1065],
    ];
    private const DURCHFLUSS_US = [
        74 => [110, 120, 130, 140, 145, 155, 165, 175, 180, 190, 195, 205, 215, 220, 230],
        76 => [110, 125, 140, 150, 165, 175, 185, 195, 205, 215, 225, 235, 240, 250, 260],
        78 => [110, 125, 145, 165, 175, 185, 200, 210, 220, 230, 240, 250, 260, 275, 285],
    ];
    /** Pumpenfrequenz je Stufe 1..15 der manuellen Betriebsart in Hz. */
    private const FREQUENZ = [
        74 => [35, 37.5, 40.5, 43, 45.5, 48, 51, 53.5, 56, 59, 61.5, 64, 66.5, 69.5, 72],
        76 => [35, 38, 41, 44, 46.5, 49.5, 52.5, 55.5, 58.5, 61.5, 64.5, 67, 70, 73, 76],
        78 => [35, 38, 41.5, 44.5, 48, 51, 54, 57.5, 60.5, 64, 67, 70, 73.5, 76.5, 80],
    ];
    public const PULS_ZEIT_MIN = 10;           // Sekunden, wie der Regler der Weboberflaeche (Schritt 5)
    public const PULS_ZEIT_MAX = 300;
    public const SERVICE_STUNDEN = 4320;       // Wartungsintervall: serviceHour zaehlt davon herunter

    /**
     * Eingehenden Text zerlegen: ein JSON-Objekt oder eine Liste von Objekten. Nur Objekte mit "title".
     * @return list<array<string,mixed>>
     */
    public static function nachrichten(string $text): array
    {
        $j = json_decode($text, true);
        if (!is_array($j)) {
            return [];
        }
        if (isset($j['title'])) {
            $j = [$j];
        }
        $out = [];
        foreach ($j as $m) {
            if (is_array($m) && isset($m['title']) && is_string($m['title'])) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** MAC-Adresse im Format des Filters (sechs Hex-Paare mit Doppelpunkt, gross geschrieben) oder ''. */
    public static function mac($v): string
    {
        return is_string($v) && preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $v) ? strtoupper($v) : '';
    }

    /** Ganze Zahl aus einem Feld oder null. */
    private static function zahl(array $m, string $k): ?int
    {
        if (!isset($m[$k]) || !is_numeric($m[$k])) {
            return null;
        }
        return (int)$m[$k];
    }

    /**
     * Unkritische Angaben aus USRDTA (keine E-Mail, kein Benutzername, kein Netz).
     * @return array{typ:int,name:string,aquarium:string,firmware:string,update:bool,einheit:int,thermo:bool}|null
     */
    public static function geraet(array $m): ?array
    {
        if (($m['title'] ?? '') !== 'USRDTA' || self::zahl($m, 'version') === null) {
            return null;
        }
        return [
            'typ' => (int)$m['version'],
            'name' => self::text($m['name'] ?? ''),
            'aquarium' => self::text($m['aqName'] ?? ''),
            'firmware' => self::firmware($m['revision'] ?? null),
            'update' => !empty($m['firmwareAvailable']),
            'einheit' => (int)($m['unit'] ?? 0) === 1 ? 1 : 0,             // 0 = l/h, 1 = gal/h
            'thermo' => ($m['tankconfig'] ?? '') === 'WITH_THERMO',        // 600T mit Heizung
        ];
    }

    /** Firmware aus revision [server, seite], z. B. 1032 -> "1.0.32"; bei zwei verschiedenen beide. */
    public static function firmware($rev): string
    {
        if (!is_array($rev) || !$rev) {
            return '';
        }
        $f = function ($v): string {
            $v = (int)$v;
            return intdiv($v, 1000) . '.' . intdiv($v % 1000, 100) . '.' . ($v % 100);
        };
        $a = $f($rev[0]);
        $b = isset($rev[1]) ? $f($rev[1]) : $a;
        return $a === $b ? $a : $a . ' / ' . $b;
    }

    /** Modell aus FILTER_DATA.version (74/76/78), bei 78 je nach Heizung 600T oder 700. */
    public static function modell(int $version, bool $thermo): string
    {
        switch ($version) {
            case 74:
                return 'professionel 5e 350';
            case 76:
                return 'professionel 5e 450';
            case 78:
                return $thermo ? 'professionel 5e 600T' : 'professionel 5e 700';
        }
        return 'professionel 5e';
    }

    /** @return list<int> Durchfluss je Stufe 0..14 (leer bei unbekanntem Modell) */
    public static function durchflussTabelle(int $version, int $einheit): array
    {
        $t = $einheit === 1 ? self::DURCHFLUSS_US : self::DURCHFLUSS_METRISCH;
        return $t[$version] ?? [];
    }

    /** @return list<float|int> Frequenz in Hz je Stufe 1..15 (Index 0..14) */
    public static function frequenzTabelle(int $version): array
    {
        return self::FREQUENZ[$version] ?? [];
    }

    /** Stufe (Index) mit dem naechstgelegenen Wert; bei Gleichstand die kleinere. -1 bei leerer Tabelle. */
    public static function naechsteStufe(array $tabelle, float $wert): int
    {
        $best = -1;
        $abst = INF;
        foreach ($tabelle as $i => $v) {
            $d = abs($v - $wert);
            if ($d < $abst - 1e-9) {
                $best = (int)$i;
                $abst = $d;
            }
        }
        return $best;
    }

    /** Betriebsart im Plugin (1..4, 0 = unbekannt) aus pumpMode, wie die Weboberflaeche des Filters (updateFilterState). */
    public static function modus(int $pumpMode): int
    {
        $m = $pumpMode & 255;
        if ($m === self::PM_PULS + 1) {
            $m = self::PM_PULS;
        } elseif ($m >= self::PM_NACHT + 1 && $m <= self::PM_NACHT + 3) {
            $m = self::PM_NACHT;
        }
        switch ($m) {
            case self::PM_NORMAL:
                return self::MODUS_KONSTANT;
            case self::PM_NACHT:
                return self::MODUS_BIO;
            case self::PM_PULS:
                return self::MODUS_PULS;
            case self::PM_EXTERNAL:
                return self::MODUS_MANUELL;
        }
        return 0;
    }

    /** Stoerung aus pumpMode: 0 keine, 1 Rotor, 2 Luft, 3 Temperatur, 9 andere. */
    public static function stoerung(int $pumpMode): int
    {
        $e = $pumpMode & 0x0F00;
        switch ($e) {
            case 0:
                return 0;
            case 512:
                return 1;
            case 768:
                return 2;
            case 1280:
                return 3;
        }
        return 9;
    }

    /**
     * FILTER_DATA in Werte des Plugins umrechnen (Einheit und Thermo-Angabe aus USRDTA).
     * Durchfluss wie die Weboberflaeche des Filters: freq * dfsFaktor * 60 / 10^6 (l/h), bei US-Einheit * 0.264172 (gal/h).
     * @return array<string,mixed>|null null = keine gueltigen Filterdaten
     */
    public static function filter(array $m, int $einheit = 0, bool $thermo = false): ?array
    {
        if (($m['title'] ?? '') !== 'FILTER_DATA') {
            return null;
        }
        foreach (['freq', 'dfsFaktor', 'pumpMode', 'filterActive', 'version'] as $k) {
            if (self::zahl($m, $k) === null) {
                return null;
            }
        }
        $version = (int)$m['version'];
        $aktiv = (int)$m['filterActive'] === 1;
        $freq = max(0, (int)$m['freq']);
        $tab = self::durchflussTabelle($version, $einheit);
        $ftab = self::frequenzTabelle($version);
        $stufe = function (?int $i) use ($tab): ?int {
            return $i !== null && isset($tab[$i]) ? $tab[$i] : null;
        };
        $dfs = (int)floor($freq * (int)$m['dfsFaktor'] * 60 / 1000000);
        if ($einheit === 1) {
            $dfs = (int)floor(0.2641720523581 * $dfs);
        }
        $freqSoll = self::zahl($m, 'freqSoll');
        $manuell = null;
        if ($freqSoll !== null && $ftab) {
            $i = self::naechsteStufe($ftab, $freqSoll / 100);
            $manuell = $i >= 0 ? $i + 1 : null;
        }
        $service = self::zahl($m, 'serviceHour');
        $run = self::zahl($m, 'runTime');
        $pm = (int)$m['pumpMode'];
        return [
            'modell_nr' => $version,
            'modell' => self::modell($version, $thermo),
            'pumpe' => $aktiv,
            'modus' => self::modus($pm),
            'pump_mode' => $pm,
            'durchfluss' => $aktiv ? $dfs : 0,
            'frequenz' => round($freq / 100, 2),
            'drehzahl' => $ftab ? (int)min(100, floor($freq / 100 / $ftab[count($ftab) - 1] * 100)) : null,
            'stoerung' => self::stoerung($pm),
            'kalibrierung' => ($pm & 0xF000) !== 0,
            'verschmutzung' => $service !== null ? (int)max(5, round(100 - $service / self::SERVICE_STUNDEN * 100)) : null,
            'service_h' => $service,
            'laufzeit_h' => $run !== null ? intdiv(max(0, $run), 60) : null,
            'konstant_stufe' => self::zahl($m, 'sollStep'),
            'konstant' => $stufe(self::zahl($m, 'sollStep')),
            'manuell_stufe' => $manuell,
            'bio_tag_stufe' => self::zahl($m, 'nm_dfs_soll_day'),
            'bio_nacht_stufe' => self::zahl($m, 'nm_dfs_soll_night'),
            'bio_tag' => $stufe(self::zahl($m, 'nm_dfs_soll_day')),
            'bio_nacht' => $stufe(self::zahl($m, 'nm_dfs_soll_night')),
            'bio_tagesbeginn' => self::zahl($m, 'end_time_night_mode'),       // Ende der Nacht = Beginn des Tages
            'bio_nachtbeginn' => self::zahl($m, 'start_time_night_mode'),
            'puls_hoch_stufe' => self::zahl($m, 'pm_dfs_soll_high'),
            'puls_tief_stufe' => self::zahl($m, 'pm_dfs_soll_low'),
            'puls_hoch' => $stufe(self::zahl($m, 'pm_dfs_soll_high')),
            'puls_tief' => $stufe(self::zahl($m, 'pm_dfs_soll_low')),
            'puls_zeit_hoch' => self::zahl($m, 'pm_time_high'),
            'puls_zeit_tief' => self::zahl($m, 'pm_time_low'),
            'pause_rest' => max(0, min(1800, (int)($m['turnOffTime'] ?? 0))),
            'fuetterpause_rest' => max(0, (int)($m['turnTimeFeeding'] ?? 0)),
            'einheit' => $einheit,
        ];
    }

    /** Text fuer Topics und Anzeige: ohne Steuerzeichen, hoechstens 40 Zeichen. */
    public static function text($s): string
    {
        $s = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($s) ? (string)$s : ''));
        $s = (string)preg_replace('/\s+/u', ' ', $s);
        // hoechstens 40 Zeichen, ohne mbstring (nicht ueberall installiert) und ohne ein UTF-8-Zeichen zu zerschneiden
        return preg_match('/^.{0,40}/us', $s, $m) ? $m[0] : '';
    }

    public static function hhmm(int $min): string
    {
        $min = max(0, min(1439, $min));
        return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
    }

    /** "HH:MM" oder Minuten 0..1439 -> Minuten; sonst null. */
    public static function minuten(string $w): ?int
    {
        $w = trim($w);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $w, $m)) {
            $h = (int)$m[1];
            $mi = (int)$m[2];
            return $h < 24 && $mi < 60 ? $h * 60 + $mi : null;
        }
        if (preg_match('/^\d{1,4}$/', $w) && (int)$w <= 1439) {
            return (int)$w;
        }
        return null;
    }

    // ------------------------------------------------------------------ Anfragen (wie die Weboberflaeche des Filters)

    public static function anfrage(string $titel, string $an): string
    {
        return (string)json_encode(['title' => $titel, 'to' => $an, 'from' => 'USER']);
    }

    public static function pumpe(string $an, bool $ein): string
    {
        return (string)json_encode(['title' => 'SET_FILTER_PUMP', 'to' => $an, 'active' => $ein ? 1 : 0, 'from' => 'USER']);
    }

    /** Konstanter Durchfluss mit Stufe 0..14. */
    public static function konstant(string $an, int $stufe): string
    {
        return (string)json_encode(['title' => 'START_FILTER_NORMAL_MODE_WITH_COMP', 'to' => $an, 'flow_rate' => $stufe, 'from' => 'USER']);
    }

    /** Manuell mit fester Frequenz in 1/100 Hz (Wert der Tabelle * 100). */
    public static function manuell(string $an, int $frequenz): string
    {
        return (string)json_encode(['title' => 'START_FILTER_NORMAL_MODE_WITHOUT_COMP', 'to' => $an, 'frequency' => $frequenz, 'from' => 'USER']);
    }

    public static function puls(string $an, int $zeitHoch, int $zeitTief, int $stufeHoch, int $stufeTief): string
    {
        return (string)json_encode(['title' => 'START_FILTER_PULSE_MODE', 'to' => $an, 'time_high' => $zeitHoch, 'time_low' => $zeitTief,
            'dfs_soll_high' => $stufeHoch, 'dfs_soll_low' => $stufeTief, 'from' => 'USER']);
    }

    /** Bio: Stufen fuer Tag und Nacht, Tagesbeginn (= Ende der Nacht) und Nachtbeginn in Minuten; sync/partnerName unveraendert zurueck. */
    public static function bio(string $an, int $stufeTag, int $stufeNacht, int $tagesbeginn, int $nachtbeginn, string $sync, string $partner): string
    {
        return (string)json_encode(['title' => 'START_NOCTURNAL_MODE', 'to' => $an, 'dfs_soll_day' => $stufeTag, 'dfs_soll_night' => $stufeNacht,
            'end_time_night_mode' => $tagesbeginn, 'start_time_night_mode' => $nachtbeginn, 'sync' => $sync, 'partnerName' => $partner, 'from' => 'USER'], JSON_UNESCAPED_UNICODE);
    }
}
