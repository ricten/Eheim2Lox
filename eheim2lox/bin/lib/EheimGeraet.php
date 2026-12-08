<?php
/**
 * Ein EHEIM professionel 5e: dauerhafte WebSocket-Verbindung, Abfrage im Takt (GET_FILTER_DATA), Befehle mit Pruefung.
 *
 * Ablauf: Nach dem Verbinden schickt der Filter von sich aus USRDTA, MESH_NETWORK und FILTER_DATA. Daraus ergibt sich die MAC des
 * Filters (Ziel "to" aller Anfragen); sie wird nie veroeffentlicht und nie geloggt. Danach fragt das Plugin im Intervall
 * GET_FILTER_DATA ab (wie die Weboberflaeche des Filters ihren Herzschlag). Bleibt die Antwort zweimal in Folge aus,
 * wird neu verbunden, mit wachsendem Abstand bis 60 s.
 *
 * Im EHEIM-Netz (Mesh) kann die Adresse auch ein anderes EHEIM-Geraet sein: dann wird der einzige Filter darin genommen.
 */
final class EheimGeraet
{
    private const ANTWORT_MAX = 5.0;       // Sekunden bis zur Antwort auf GET_FILTER_DATA
    private const DETAILS = 300;           // USRDTA (Firmware, Update) alle 5 Minuten neu anfragen
    private const BEFEHL_WARTEN = 8.0;     // Sekunden, bis der Filter einen Befehl uebernommen haben muss
    private const TYPEN = [1 => 'HC', 3 => 'LEDcontrol', 5 => 'thermocontrol+e', 6 => 'autofeeder+', 9 => 'pHcontrol+e', 15 => 'LEDcontrol+e', 16 => 'RGBcontrol+e',
        17 => 'classicLEDcontrol+e', 18 => 'classicVARIO+e'];

    public string $name;
    public string $host;
    public bool $online = false;
    /** mindestens eine Abfrage abgeschlossen (erfolgreich oder nicht) */
    public bool $abgefragt = false;
    public string $fehler = '';
    /** Zeitpunkt der letzten Filterdaten (Unix-Zeit) */
    public int $letzteAbfrage = 0;
    /** @var array<string,mixed>|null umgerechnete Filterdaten (EheimProtokoll::filter) */
    public ?array $filter = null;
    /** @var array<string,mixed>|null unkritische Angaben des Filters (EheimProtokoll::geraet) */
    public ?array $info = null;

    private ?array $roh = null;            // letzte FILTER_DATA des Filters
    private string $mac = '';              // MAC des Filters (nur fuer "to")
    private string $hub = '';              // MAC des Geraets an der Adresse
    /** @var array<string,array> USRDTA je MAC */
    private array $usrdta = [];
    /** @var array<string,array> letzte FILTER_DATA je MAC */
    private array $rohJe = [];
    private EheimWs $ws;
    private Logger $log;
    private int $fehlschlaege = 0;
    private float $naechsterVersuch = 0.0;
    private ?float $anfrageSeit = null;
    private float $faellig = 0.0;
    private float $datenZeit = 0.0;
    private float $detailsZeit = 0.0;
    private bool $gemeldet = false;        // "verbunden"-Meldung schon geloggt

    public function __construct(string $name, string $host, Logger $log)
    {
        $this->name = $name;
        $this->host = $host;
        $this->log = $log;
        $this->ws = new EheimWs();
    }

    public function sofort(): void
    {
        $this->faellig = 0.0;
        $this->naechsterVersuch = 0.0;
    }

    public function schliessen(): void
    {
        $this->ws->schliessen();
    }

    /** Verbindung pflegen: verbinden, Nachrichten lesen, im Takt abfragen. Kurz, ausser beim Verbinden (hoechstens 3 s). */
    public function pflegen(float $now, int $intervall): void
    {
        if (!$this->ws->verbunden()) {
            if ($now < $this->naechsterVersuch) {
                return;
            }
            if (!$this->verbinden()) {
                $this->fehlschlag($this->ws->fehler(), $now, $intervall);
                return;
            }
            $this->anfrageSeit = $now;     // der Filter schickt seine Daten von selbst
        }
        $this->empfangen($now);
        if (!$this->ws->verbunden()) {
            $this->fehlschlag($this->ws->fehler(), $now, $intervall);
            return;
        }
        if ($this->anfrageSeit !== null) {
            if ($this->datenZeit >= $this->anfrageSeit) {
                $this->anfrageSeit = null;
                $this->erfolg();
                $this->faellig = $now + $intervall;
            } elseif ($now - $this->anfrageSeit > self::ANTWORT_MAX) {
                $this->anfrageSeit = null;
                $this->fehlschlag($this->mac === '' ? $this->keinFilterGrund() : 'Der Filter antwortet nicht auf Anfragen', $now, $intervall);
                return;
            }
        }
        if ($this->anfrageSeit === null && $now >= $this->faellig && $this->mac !== '') {
            if ($now - $this->detailsZeit >= self::DETAILS) {
                $this->detailsZeit = $now;
                $this->ws->senden(EheimProtokoll::anfrage('GET_USRDTA', $this->mac));
            }
            if ($this->ws->senden(EheimProtokoll::anfrage('GET_FILTER_DATA', $this->mac))) {
                $this->anfrageSeit = $now;
            }
        }
    }

    /**
     * Einmal lesen (Selbstpruefung der Weboberflaeche): verbinden, auf die Filterdaten warten, trennen. Nur lesend.
     */
    public function lesenEinmal(float $timeout = 6.0): bool
    {
        if (!$this->verbinden()) {
            $this->fehler = $this->ws->fehler();
            $this->abgefragt = true;
            return false;
        }
        $start = microtime(true);
        $gefragt = false;
        while (microtime(true) - $start < $timeout) {
            $this->empfangen(microtime(true));
            if (!$this->ws->verbunden()) {
                $this->fehler = $this->ws->fehler();
                $this->abgefragt = true;
                return false;
            }
            if ($this->datenZeit > 0) {
                $this->ws->schliessen();
                $this->online = true;
                $this->abgefragt = true;
                $this->fehler = '';
                return true;
            }
            if (!$gefragt && $this->mac !== '' && microtime(true) - $start > 1.5) {
                $gefragt = true;
                $this->ws->senden(EheimProtokoll::anfrage('GET_FILTER_DATA', $this->mac));
            }
            usleep(50000);
        }
        $this->fehler = $this->mac === '' ? $this->keinFilterGrund() : 'Der Filter antwortet nicht auf Anfragen';
        $this->abgefragt = true;
        $this->ws->schliessen();
        return false;
    }

    /**
     * Befehl ausfuehren (Wert schon geprueft): Nachricht senden, dann warten, bis die Filterdaten das Ergebnis zeigen.
     * @return string Schlussquittung: "ausgefuehrt" oder "abgelehnt: <Grund>"
     */
    public function ausfuehren(string $befehl, string $wert, int $intervall): string
    {
        if (!$this->ws->verbunden() || $this->roh === null || $this->filter === null || $this->mac === '' || !$this->online) {
            return 'abgelehnt: Der Filter ist nicht erreichbar' . ($this->fehler !== '' ? ' (' . $this->fehler . ')' : '');
        }
        $n = EheimBefehle::nachricht($befehl, $wert, $this->roh, $this->filter, $this->mac);
        if (is_string($n)) {
            return 'abgelehnt: ' . $n;
        }
        [$json, $erwartet] = $n;
        if (EheimBefehle::erreicht($erwartet, $this->filter)) {
            return 'ausgefuehrt';          // steht schon so im Filter, nichts zu senden
        }
        $start = microtime(true);
        if (!$this->ws->senden($json)) {
            return 'abgelehnt: Verbindung zum Filter unterbrochen';
        }
        $this->log->debug($this->name . ': gesendet ' . (string)(json_decode($json, true)['title'] ?? ''));
        $naechste = $start + 0.5;
        while (microtime(true) - $start < self::BEFEHL_WARTEN) {
            $this->empfangen(microtime(true));
            if (!$this->ws->verbunden()) {
                return 'abgelehnt: Verbindung zum Filter unterbrochen';
            }
            if ($this->datenZeit > $start && EheimBefehle::erreicht($erwartet, $this->filter)) {
                $this->faellig = microtime(true) + $intervall;
                return 'ausgefuehrt';
            }
            if (microtime(true) >= $naechste) {
                $naechste += 1.5;
                $this->ws->senden(EheimProtokoll::anfrage('GET_FILTER_DATA', $this->mac));
            }
            usleep(50000);
        }
        return 'abgelehnt: Der Filter hat den Befehl nicht übernommen';
    }

    // ------------------------------------------------------------------ intern

    private function verbinden(): bool
    {
        $this->mac = '';
        $this->hub = '';
        $this->usrdta = [];
        $this->rohJe = [];
        $this->datenZeit = 0.0;
        $this->detailsZeit = microtime(true);      // USRDTA kommt beim Verbinden ohnehin
        if (!$this->ws->verbinden($this->host)) {
            return false;
        }
        $this->log->debug($this->name . ': WebSocket verbunden');
        return true;
    }

    /** Eingegangene Nachrichten verarbeiten; Filterdaten nur vom gewaehlten Filter. */
    private function empfangen(float $now): void
    {
        $neu = [];
        foreach ($this->ws->lesen() as $text) {
            foreach (EheimProtokoll::nachrichten($text) as $m) {
                $von = EheimProtokoll::mac($m['from'] ?? '');
                switch ($m['title']) {
                    case 'MESH_NETWORK':
                        if ($von !== '') {
                            $this->hub = $von;
                        }
                        break;
                    case 'USRDTA':
                        $g = EheimProtokoll::geraet($m);
                        if ($g !== null && $von !== '') {
                            $this->usrdta[$von] = $g;
                        }
                        break;
                    case 'FILTER_DATA':
                        if ($von !== '') {
                            $this->rohJe[$von] = $m;
                            $neu[$von] = true;
                        }
                        break;
                }
                // alles andere (CLOCK, NET_ST, NET_AP, REQ_KEEP_ALIVE, ...) wird nicht gebraucht und nicht gespeichert
            }
        }
        $this->mac = $this->waehleFilter();
        if ($this->mac === '') {
            return;
        }
        $this->info = $this->usrdta[$this->mac] ?? $this->info;
        if (isset($neu[$this->mac])) {
            $einheit = $this->info !== null ? (int)$this->info['einheit'] : 0;
            $f = EheimProtokoll::filter($this->rohJe[$this->mac], $einheit, $this->info !== null && $this->info['thermo']);
            if ($f !== null) {
                $this->roh = $this->rohJe[$this->mac];
                $this->filter = $f;
                $this->datenZeit = $now;
                $this->letzteAbfrage = time();
            }
        }
    }

    /** MAC des Filters: das Geraet an der Adresse, wenn es ein Filter ist, sonst der einzige Filter im EHEIM-Netz. */
    private function waehleFilter(): string
    {
        $kandidaten = [];
        foreach ($this->usrdta as $mac => $g) {
            if ($g['typ'] === EheimProtokoll::TYP_FILTER) {
                $kandidaten[$mac] = true;
            }
        }
        foreach (array_keys($this->rohJe) as $mac) {
            if (!isset($this->usrdta[$mac]) || $this->usrdta[$mac]['typ'] === EheimProtokoll::TYP_FILTER) {
                $kandidaten[$mac] = true;
            }
        }
        if ($this->hub !== '' && isset($kandidaten[$this->hub])) {
            return $this->hub;
        }
        return count($kandidaten) === 1 ? (string)array_key_first($kandidaten) : '';
    }

    private function keinFilterGrund(): string
    {
        $filter = 0;
        $andere = [];
        foreach ($this->usrdta as $g) {
            if ($g['typ'] === EheimProtokoll::TYP_FILTER) {
                $filter++;
            } else {
                $andere[] = self::TYPEN[$g['typ']] ?? 'Gerätetyp ' . $g['typ'];
            }
        }
        if ($filter > 1) {
            return 'Mehrere Filter im EHEIM-Netz: bitte die Adresse des Filters selbst eintragen';
        }
        if ($andere) {
            return 'An dieser Adresse ist kein EHEIM professionel 5e (gefunden: ' . implode(', ', array_unique($andere)) . ')';
        }
        return 'Das Gerät hat keine Filterdaten geschickt (ist das ein EHEIM professionel 5e?)';
    }

    private function erfolg(): void
    {
        if (!$this->gemeldet) {
            $this->gemeldet = true;
            $this->log->info($this->name . ': verbunden, ' . ($this->filter['modell'] ?? 'professionel 5e') . ($this->info !== null && $this->info['firmware'] !== '' ? ', Firmware ' . $this->info['firmware'] : ''));
        } elseif (!$this->online) {
            $this->log->info($this->name . ': Filter wieder erreichbar');
        }
        $this->online = true;
        $this->abgefragt = true;
        $this->fehlschlaege = 0;
        $this->fehler = '';
    }

    private function fehlschlag(string $grund, float $now, int $intervall): void
    {
        $this->fehlschlaege++;
        $this->abgefragt = true;
        $this->fehler = $grund !== '' ? $grund : 'Verbindung zum Filter fehlgeschlagen';
        $war = $this->online;
        if ($this->fehlschlaege >= 2 || $this->filter === null) {
            $this->online = false;
            $this->ws->schliessen();
        }
        $warten = (int)min(60, max($intervall, $intervall * (2 ** min(6, $this->fehlschlaege - 1))));
        if ($this->ws->verbunden()) {
            $this->faellig = $now + $intervall;           // erster Fehlschlag bei offener Verbindung: im Takt nochmal fragen
        } else {
            $this->naechsterVersuch = $now + $warten;
        }
        if ($war && !$this->online) {
            $this->log->warn($this->name . ': Filter nicht erreichbar: ' . $this->fehler);
        }
        $this->log->warn($this->name . ': ' . $this->fehler . '. Neuer Versuch in ' . ($this->ws->verbunden() ? $intervall : $warten) . ' s.', 'fehlschlag-' . $this->name . '-' . $this->fehler);
    }
}
