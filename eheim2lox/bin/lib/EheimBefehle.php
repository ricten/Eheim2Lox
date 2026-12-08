<?php
/**
 * Befehle aus Loxone: eheim/befehl/<filter>/<befehl> = Wert, Quittung unter .../quittung (nie retained).
 * Reine Funktionen (kein Netzzugriff): Topic zerlegen, Wert pruefen, Nachricht an den Filter bauen und das erwartete Ergebnis.
 * Ausgefuehrt wird in EheimGeraet.
 *
 * Wie in der Weboberflaeche des Filters startet jede Einstellung einer Betriebsart diese Betriebsart (z. B. bio_tag schaltet auf Bio);
 * die uebrigen Werte der Betriebsart bleiben, wie sie im Filter stehen. "pumpe 0" ist die Wartungspause des Filters:
 * er laeuft nach der Pausenzeit des Geraets (laut seiner Weboberflaeche 10 Minuten) von selbst wieder an.
 */
final class EheimBefehle
{
    /** Befehl => Bezeichnung. */
    public const LISTE = [
        'pumpe' => 'Pumpe an (1) oder Wartungspause (0, der Filter läuft danach von selbst wieder an)',
        'modus' => 'Betriebsart: 1 Konstant, 2 Bio, 3 Puls, 4 Manuell (Bio und Puls mit den im Filter gespeicherten Werten, Konstant und Manuell mit dem aktuellen Durchfluss)',
        'konstant' => 'Konstanter Durchfluss in l/h (nächste Stufe des Filters), schaltet auf Konstant',
        'manuell' => 'Feste Drehzahl Stufe 1–15, schaltet auf Manuell',
        'bio_tag' => 'Bio: Durchfluss am Tag in l/h, schaltet auf Bio',
        'bio_nacht' => 'Bio: Durchfluss in der Nacht in l/h, schaltet auf Bio',
        'bio_tagesbeginn' => 'Bio: Beginn des Tages (HH:MM oder Minuten 0–1439), schaltet auf Bio',
        'bio_nachtbeginn' => 'Bio: Beginn der Nacht (HH:MM oder Minuten 0–1439), schaltet auf Bio',
        'puls_hoch' => 'Puls: hoher Durchfluss in l/h, schaltet auf Puls',
        'puls_tief' => 'Puls: niedriger Durchfluss in l/h, schaltet auf Puls',
        'puls_zeit_hoch' => 'Puls: Dauer des hohen Durchflusses in s (10–300, Schritt 5), schaltet auf Puls',
        'puls_zeit_tief' => 'Puls: Dauer des niedrigen Durchflusses in s (10–300, Schritt 5), schaltet auf Puls',
    ];
    private const MODUS_NAMEN = ['konstant' => 1, 'bio' => 2, 'puls' => 3, 'manuell' => 4];
    private const STUFE_MAX = 14;

    /** Befehlstopic zerlegen; Quittungen (…/quittung) und Fremdes ergeben null. @return array{0:string,1:string}|null [filter, befehl] */
    public static function parseTopic(string $topic): ?array
    {
        // ".../quittung" ist nie ein Befehl (das Plugin abonniert eheim/befehl/# und bekommt seine eigenen Quittungen zurueck)
        return preg_match('#^eheim/befehl/([a-z0-9_-]+)/([a-z_]+)$#', $topic, $m) && $m[2] !== 'quittung' ? [$m[1], $m[2]] : null;
    }

    /** Grund, warum ein Topic unter eheim/befehl/ kein Befehl ist (ohne "abgelehnt: "), oder null. */
    public static function topicFehler(string $topic): ?string
    {
        if (strpos($topic, 'eheim/befehl/') !== 0 || substr($topic, -9) === '/quittung' || self::parseTopic($topic) !== null) {
            return null;
        }
        return 'Topic ungültig, erwartet eheim/befehl/<filter>/<befehl>';
    }

    /** Zahl mit Punkt oder Komma, sonst null. */
    public static function zahl(string $w): ?float
    {
        $w = str_replace(',', '.', trim($w));
        return preg_match('/^-?\d+(\.\d+)?$/', $w) ? (float)$w : null;
    }

    /**
     * Prueft Freigabe und Wert (nur die Form; was der Filter kann, prueft nachricht()).
     * Liefert null (in Ordnung) oder den Ablehnungsgrund (ohne "abgelehnt: ").
     */
    public static function pruefen(array $cfg, bool $bekannt, string $befehl, string $wert): ?string
    {
        if (!isset(self::LISTE[$befehl])) {
            return 'unbekannter Befehl';
        }
        if (empty($cfg['befehle'])) {
            return 'Befehle sind gesperrt (im Plugin unter Einstellungen freigeben)';
        }
        if (!$bekannt) {
            return 'unbekannter Filter (im Plugin eingetragen und aktiv?)';
        }
        $w = strtolower(trim($wert));
        $z = self::zahl($w);
        switch ($befehl) {
            case 'pumpe':
                return preg_match('/^[01]$/', $w) ? null : 'ungültiger Wert (0 oder 1)';
            case 'modus':
                return self::modus($w) !== null ? null : 'ungültiger Wert (1 Konstant, 2 Bio, 3 Puls, 4 Manuell)';
            case 'manuell':
                return $z !== null && $z == (int)$z && $z >= 1 && $z <= 15 ? null : 'ungültiger Wert (Stufe 1 bis 15)';
            case 'bio_tagesbeginn':
            case 'bio_nachtbeginn':
                return EheimProtokoll::minuten($w) !== null ? null : 'ungültiger Wert (HH:MM oder Minuten 0 bis 1439)';
            case 'puls_zeit_hoch':
            case 'puls_zeit_tief':
                return $z !== null && $z >= EheimProtokoll::PULS_ZEIT_MIN && $z <= EheimProtokoll::PULS_ZEIT_MAX ? null : 'ungültiger Wert (10 bis 300 Sekunden)';
        }
        // Durchfluss: konstant, bio_tag, bio_nacht, puls_hoch, puls_tief
        return $z !== null && $z > 0 && $z <= 5000 ? null : 'ungültiger Wert (Durchfluss in l/h, z. B. 600)';
    }

    /** Betriebsart aus "1".."4" oder dem Namen. */
    public static function modus(string $w): ?int
    {
        $w = strtolower(trim($w));
        if (isset(self::MODUS_NAMEN[$w])) {
            return self::MODUS_NAMEN[$w];
        }
        return preg_match('/^[1-4]$/', $w) ? (int)$w : null;
    }

    private static function stufe($v): int
    {
        return max(0, min(self::STUFE_MAX, (int)$v));
    }

    /** Pulszeit wie der Regler der Weboberflaeche: 10..300 s, Schritt 5 (Werte bis 5 s setzt die Oberflaeche auf 10). */
    private static function pulsZeit($v): int
    {
        $v = (int)$v;
        if ($v <= 5) {
            return 10;
        }
        return max(EheimProtokoll::PULS_ZEIT_MIN, min(EheimProtokoll::PULS_ZEIT_MAX, (int)(round($v / 5) * 5)));
    }

    /**
     * Nachricht an den Filter und erwartetes Ergebnis.
     * @param array $roh letzte FILTER_DATA (Rohwerte des Filters)
     * @param array $f   dieselben Daten umgerechnet (EheimProtokoll::filter)
     * @return array{0:string,1:array<string,mixed>}|string  [JSON, erwartete Werte in $f] oder Ablehnungsgrund
     */
    public static function nachricht(string $befehl, string $wert, array $roh, array $f, string $mac)
    {
        $w = trim($wert);
        $version = (int)$roh['version'];
        $tab = EheimProtokoll::durchflussTabelle($version, (int)$f['einheit']);
        $ftab = EheimProtokoll::frequenzTabelle($version);
        if (!$tab || !$ftab) {
            return 'Das Modell des Filters ist unbekannt (FILTER_DATA version ' . $version . '), Befehle nur für professionel 5e 350, 450, 600T und 700';
        }
        // aktuelle Werte der Betriebsarten (wie die Weboberflaeche sie zurueckschickt)
        $konstant = self::stufe($roh['sollStep'] ?? 0);
        $freqSoll = (int)($roh['freqSoll'] ?? (int)($ftab[0] * 100));
        $bio = [self::stufe($roh['nm_dfs_soll_day'] ?? 0), self::stufe($roh['nm_dfs_soll_night'] ?? 0), max(0, min(1439, (int)($roh['end_time_night_mode'] ?? 480))),
            max(0, min(1439, (int)($roh['start_time_night_mode'] ?? 1200)))];
        $puls = [self::pulsZeit($roh['pm_time_high'] ?? 10), self::pulsZeit($roh['pm_time_low'] ?? 10), self::stufe($roh['pm_dfs_soll_high'] ?? 0), self::stufe($roh['pm_dfs_soll_low'] ?? 0)];
        $sync = is_string($roh['sync'] ?? null) ? $roh['sync'] : '';
        $partner = is_string($roh['partnerName'] ?? null) ? $roh['partnerName'] : '';
        $z = self::zahl($w);
        $lh = $z !== null ? EheimProtokoll::naechsteStufe($tab, $z) : -1;

        switch ($befehl) {
            case 'pumpe':
                return [EheimProtokoll::pumpe($mac, $w === '1'), ['pumpe' => $w === '1']];
            case 'modus':
                $m = (int)self::modus($w);
                if ($m === EheimProtokoll::MODUS_KONSTANT) {
                    return [EheimProtokoll::konstant($mac, $konstant), ['modus' => $m]];
                }
                if ($m === EheimProtokoll::MODUS_BIO) {
                    return [EheimProtokoll::bio($mac, $bio[0], $bio[1], $bio[2], $bio[3], $sync, $partner), ['modus' => $m]];
                }
                if ($m === EheimProtokoll::MODUS_PULS) {
                    return [EheimProtokoll::puls($mac, $puls[0], $puls[1], $puls[2], $puls[3]), ['modus' => $m]];
                }
                return [EheimProtokoll::manuell($mac, $freqSoll), ['modus' => $m]];
            case 'konstant':
                return [EheimProtokoll::konstant($mac, $lh), ['modus' => EheimProtokoll::MODUS_KONSTANT, 'konstant_stufe' => $lh]];
            case 'manuell':
                $s = (int)$z;
                return [EheimProtokoll::manuell($mac, (int)round($ftab[$s - 1] * 100)), ['modus' => EheimProtokoll::MODUS_MANUELL, 'manuell_stufe' => $s]];
            case 'bio_tag':
            case 'bio_nacht':
            case 'bio_tagesbeginn':
            case 'bio_nachtbeginn':
                $i = ['bio_tag' => 0, 'bio_nacht' => 1, 'bio_tagesbeginn' => 2, 'bio_nachtbeginn' => 3][$befehl];
                $bio[$i] = $i < 2 ? $lh : (int)EheimProtokoll::minuten($w);
                if ($bio[2] === $bio[3]) {
                    return 'Tagesbeginn und Nachtbeginn dürfen nicht gleich sein';
                }
                return [EheimProtokoll::bio($mac, $bio[0], $bio[1], $bio[2], $bio[3], $sync, $partner), ['modus' => EheimProtokoll::MODUS_BIO,
                    'bio_tag_stufe' => $bio[0], 'bio_nacht_stufe' => $bio[1], 'bio_tagesbeginn' => $bio[2], 'bio_nachtbeginn' => $bio[3]]];
            case 'puls_hoch':
            case 'puls_tief':
            case 'puls_zeit_hoch':
            case 'puls_zeit_tief':
                $i = ['puls_zeit_hoch' => 0, 'puls_zeit_tief' => 1, 'puls_hoch' => 2, 'puls_tief' => 3][$befehl];
                $puls[$i] = $i < 2 ? self::pulsZeit($z) : $lh;
                return [EheimProtokoll::puls($mac, $puls[0], $puls[1], $puls[2], $puls[3]), ['modus' => EheimProtokoll::MODUS_PULS,
                    'puls_zeit_hoch' => $puls[0], 'puls_zeit_tief' => $puls[1], 'puls_hoch_stufe' => $puls[2], 'puls_tief_stufe' => $puls[3]]];
        }
        return 'unbekannter Befehl';
    }

    /** Hat der Filter das erwartete Ergebnis? */
    public static function erreicht(array $erwartet, array $f): bool
    {
        foreach ($erwartet as $k => $v) {
            if (!array_key_exists($k, $f) || $f[$k] !== $v) {
                return false;
            }
        }
        return true;
    }
}
