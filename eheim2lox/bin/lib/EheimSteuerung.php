<?php
/**
 * Alle Filter des Plugins: Verbindungen pflegen, Befehle aus Loxone (Warteschlange) und die MQTT-Werte.
 *
 * Befehle: je Filter und Befehl wartet hoechstens einer. Ein neuerer gleichen Namens ersetzt den wartenden (der alte bekommt
 * "abgelehnt: durch neueren Befehl ersetzt"), so laufen die vielen Werte eines Loxone-Reglers nicht auf. Verschiedene Befehle
 * (z. B. bio_tag und bio_nacht) werden nacheinander ausgefuehrt. Zwischen zwei Befehlen an denselben Filter liegt mindestens 1 s.
 */
final class EheimSteuerung
{
    private const REFRESH = 300;           // alle Werte alle 5 Minuten erneut senden
    private const BEFEHL_ABSTAND = 1.0;

    private array $cfg = [];
    /** @var array<string,EheimGeraet> */
    private array $geraete = [];
    /** @var array<string,array<string,array{0:string,1:string}>> wartende Befehle: [filter][befehl] = [wert, topic] */
    private array $warten = [];
    /** @var array<string,float> */
    private array $befehlFrei = [];
    private array $sent = [];
    /** @var list<array{0:string,1:string}> [topic der Quittung, text] */
    private array $acks = [];
    private Logger $log;

    public function __construct(Logger $log)
    {
        $this->log = $log;
    }

    public function configure(array $cfg): void
    {
        $this->cfg = $cfg;
        $neu = [];
        foreach (EheimConfig::aktiveGeraete($cfg) as $g) {
            $alt = $this->geraete[$g['name']] ?? null;
            $neu[$g['name']] = $alt !== null && $alt->host === $g['host'] ? $alt : new EheimGeraet($g['name'], $g['host'], $this->log);
        }
        foreach ($this->geraete as $name => $g) {
            if (!isset($neu[$name]) || $neu[$name] !== $g) {
                $g->schliessen();
            }
        }
        foreach (array_keys($this->warten) as $name) {
            if (!isset($neu[$name])) {
                foreach ($this->warten[$name] as [, $topic]) {
                    $this->acks[] = [$topic . '/quittung', 'abgelehnt: Filter wurde aus den Einstellungen entfernt'];
                }
                unset($this->warten[$name]);
            }
        }
        $this->geraete = $neu;
    }

    public function sofort(): void
    {
        foreach ($this->geraete as $g) {
            $g->sofort();
        }
    }

    public function schliessen(): void
    {
        foreach ($this->geraete as $g) {
            $g->schliessen();
        }
    }

    /** Befehl aus Loxone annehmen. @return string|null erste Quittung; null = kein Befehl (z. B. Quittung) */
    public function befehl(string $topic, string $wert): ?string
    {
        $t = EheimBefehle::parseTopic($topic);
        if ($t === null) {
            $f = EheimBefehle::topicFehler($topic);
            if ($f !== null) {
                $this->log->warn('Befehl auf ' . $topic . ' abgelehnt: ' . $f, 'topic-ungueltig');
                return 'abgelehnt: ' . $f;
            }
            return null;
        }
        [$name, $befehl] = $t;
        $grund = EheimBefehle::pruefen($this->cfg, isset($this->geraete[$name]), $befehl, $wert);
        if ($grund !== null) {
            $this->log->warn("Befehl $name/$befehl abgelehnt: $grund", 'befehl-' . $name . '-' . $befehl);
            return 'abgelehnt: ' . $grund;
        }
        if (isset($this->warten[$name][$befehl])) {
            $this->acks[] = [$this->warten[$name][$befehl][1] . '/quittung', 'abgelehnt: durch neueren Befehl ersetzt'];
        }
        $this->warten[$name][$befehl] = [trim($wert), $topic];
        $this->log->info("Befehl $name/$befehl " . trim($wert) . ' angenommen');
        return 'angenommen';
    }

    /** Verbindungen pflegen und hoechstens einen wartenden Befehl ausfuehren. */
    public function tick(float $now): void
    {
        $intervall = (int)($this->cfg['intervall'] ?? EheimConfig::INTERVALL_STD);
        foreach ($this->geraete as $g) {
            $g->pflegen($now, $intervall);
        }
        foreach ($this->warten as $name => $befehle) {
            if (!$befehle || microtime(true) < ($this->befehlFrei[$name] ?? 0.0)) {
                continue;
            }
            $befehl = (string)array_key_first($befehle);
            [$wert, $topic] = $befehle[$befehl];
            unset($this->warten[$name][$befehl]);
            if (!$this->warten[$name]) {
                unset($this->warten[$name]);
            }
            $ergebnis = $this->geraete[$name]->ausfuehren($befehl, $wert, $intervall);
            $this->befehlFrei[$name] = microtime(true) + self::BEFEHL_ABSTAND;
            $this->acks[] = [$topic . '/quittung', $ergebnis];
            if ($ergebnis === 'ausgefuehrt') {
                $this->log->info("Befehl $name/$befehl $wert ausgeführt");
            } else {
                $this->log->warn("Befehl $name/$befehl $wert " . $ergebnis);
            }
            return;
        }
    }

    /** @return list<array{0:string,1:string}> */
    public function takeAcks(): array
    {
        $a = $this->acks;
        $this->acks = [];
        return $a;
    }

    // ------------------------------------------------------------------ Werte

    /** Alle aktuellen Topics (voller Pfad) mit Werten. @return array<string,string> */
    public function werte(): array
    {
        $t = [];
        foreach ($this->geraete as $name => $g) {
            if (!$g->abgefragt) {
                continue;
            }
            $b = 'eheim/' . $name . '/';
            $t[$b . 'online'] = $g->online ? '1' : '0';
            $f = $g->filter;
            if ($f === null) {
                continue;
            }
            $zahl = function (string $topic, $v) use (&$t, $b): void {
                if ($v !== null) {
                    $t[$b . $topic] = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
                }
            };
            $zahl('pumpe', $f['pumpe']);
            $zahl('modus', $f['modus']);
            $t[$b . 'modus_text'] = EheimProtokoll::MODUS_TEXT[$f['modus']] ?? 'unbekannt';
            $zahl('durchfluss', $f['durchfluss']);
            $zahl('frequenz', $f['frequenz']);
            $zahl('drehzahl', $f['drehzahl']);
            $zahl('verschmutzung', $f['verschmutzung']);
            $zahl('service_h', $f['service_h']);
            $zahl('laufzeit_h', $f['laufzeit_h']);
            $zahl('stoerung', $f['stoerung']);
            $t[$b . 'stoerung_text'] = EheimProtokoll::STOERUNG_TEXT[$f['stoerung']] ?? 'Störung';
            $zahl('kalibrierung', $f['kalibrierung']);
            $zahl('pause_rest', $f['pause_rest']);
            $zahl('fuetterpause_rest', $f['fuetterpause_rest']);
            $zahl('konstant', $f['konstant']);
            $zahl('manuell_stufe', $f['manuell_stufe']);
            $zahl('bio_tag', $f['bio_tag']);
            $zahl('bio_nacht', $f['bio_nacht']);
            $zahl('bio_tagesbeginn', $f['bio_tagesbeginn']);
            $zahl('bio_nachtbeginn', $f['bio_nachtbeginn']);
            $zahl('puls_hoch', $f['puls_hoch']);
            $zahl('puls_tief', $f['puls_tief']);
            $zahl('puls_zeit_hoch', $f['puls_zeit_hoch']);
            $zahl('puls_zeit_tief', $f['puls_zeit_tief']);
            $t[$b . 'modell'] = $f['modell'];
            if ($g->info !== null) {
                if ($g->info['firmware'] !== '') {
                    $t[$b . 'firmware'] = $g->info['firmware'];
                }
                $t[$b . 'update'] = $g->info['update'] ? '1' : '0';
            }
        }
        return $t;
    }

    /** Geaenderte Werte (und alle 5 Minuten alle) senden. @return int Zahl der gesendeten Topics */
    public function veroeffentlichen(MqttClient $out, int $now): int
    {
        $n = 0;
        foreach ($this->werte() as $key => $v) {
            if (!isset($this->sent[$key]) || $this->sent[$key][0] !== $v || $now - $this->sent[$key][1] >= self::REFRESH) {
                if ($out->publish($key, $v)) {
                    $this->sent[$key] = [$v, $now];
                    $n++;
                }
            }
        }
        return $n;
    }

    public function vergesseGesendet(): void
    {
        $this->sent = [];
    }

    // ------------------------------------------------------------------ Zustand

    /**
     * Zustand fuer status.json, Healthcheck und die Weboberflaeche (ohne Adressen, MAC, E-Mail und WLAN-Daten).
     * ok = Einstellungen in Ordnung und alle bisher abgefragten Filter erreichbar (noch nicht abgefragte zaehlen nicht).
     * Eine Stoerung am Filter selbst steht im Topic stoerung und im Healthcheck, nicht in ok.
     */
    public function status(): array
    {
        $problem = EheimConfig::problem($this->cfg);
        $geraete = [];
        $fehler = [];
        foreach ($this->geraete as $name => $g) {
            $geraete[$name] = ['online' => $g->online, 'abgefragt' => $g->abgefragt, 'fehler' => $g->fehler, 'ts' => $g->letzteAbfrage, 'filter' => $g->filter, 'info' => $g->info];
            if ($g->abgefragt && !$g->online) {
                $fehler[] = $name . ': ' . ($g->fehler !== '' ? $g->fehler : 'nicht erreichbar');
            }
        }
        $error = $problem !== '' ? $problem : ($fehler ? $fehler[0] : '');
        return ['ok' => $problem === '' && !$fehler, 'error' => $error, 'geraete' => $geraete];
    }
}
