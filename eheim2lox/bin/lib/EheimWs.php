<?php
/**
 * Kleiner WebSocket-Client (RFC 6455, nur ws://, Textnachrichten) fuer die Filtersteuerung EHEIM Digital.
 * Ohne Erweiterungen (nur Streams), laeuft ab PHP 7.4. Lesen ist nicht blockierend: lesen() liefert, was gerade da ist.
 *
 * Der Filter erreicht man unter ws://<adresse>/ws (Port 80, keine Anmeldung). Direkt nach dem Verbinden schickt er von sich aus
 * seine Daten (USRDTA, CLOCK, NET_ST, NET_AP, MESH_NETWORK, FILTER_DATA).
 */
final class EheimWs
{
    private const MAX_NACHRICHT = 1048576;     // groessere Nachrichten gelten als Fehler (der Filter schickt wenige KB)

    /** @var resource|null */
    private $sock = null;
    private string $puffer = '';
    private string $teile = '';                // Fortsetzungsrahmen einer zerteilten Nachricht
    private string $fehler = '';

    public function verbunden(): bool
    {
        return $this->sock !== null;
    }

    public function fehler(): string
    {
        return $this->fehler;
    }

    /**
     * Verbindet und fuehrt den Handshake aus. $adresse = Host oder IP, optional mit :Port.
     * Fehlertexte sind fuer Nutzer gedacht (ohne Adresse, die gehoert nicht ins Log).
     */
    public function verbinden(string $adresse, float $timeout = 3.0): bool
    {
        $this->schliessen();
        $this->fehler = '';
        [$host, $port] = self::hostPort($adresse);
        $errno = 0;
        $errstr = '';
        $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $timeout);
        if ($s === false) {
            $this->fehler = self::verbindungsFehler($errno, $errstr, $host);
            return false;
        }
        stream_set_timeout($s, (int)ceil($timeout));
        $schluessel = base64_encode(random_bytes(16));
        $anfrage = "GET /ws HTTP/1.1\r\nHost: " . $host . ($port !== 80 ? ':' . $port : '') . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $schluessel\r\nSec-WebSocket-Version: 13\r\nUser-Agent: Eheim2Lox/" . AppVersion::CURRENT . " (LoxBerry-Plugin)\r\n\r\n";
        if (@fwrite($s, $anfrage) !== strlen($anfrage)) {
            fclose($s);
            $this->fehler = 'Verbindung zum Filter fehlgeschlagen (Senden nicht möglich)';
            return false;
        }
        // Antwort des Handshakes lesen (bis zur Leerzeile), nicht blockierend mit fester Frist (verhaelt sich unter Linux und Windows gleich);
        // was nach der Leerzeile kommt, sind schon die ersten Rahmen
        stream_set_blocking($s, false);
        $kopf = '';
        $ende = microtime(true) + $timeout;
        while (strpos($kopf, "\r\n\r\n") === false) {
            if (microtime(true) > $ende || strlen($kopf) > 16384) {
                fclose($s);
                $this->fehler = 'Zeitüberschreitung: der Filter antwortet nicht (Strom, WLAN und Adresse prüfen)';
                return false;
            }
            $c = @fread($s, 4096);
            if ($c === false || ($c === '' && feof($s))) {
                fclose($s);
                $this->fehler = 'Verbindung zum Filter fehlgeschlagen (vom Gerät geschlossen)';
                return false;
            }
            if ($c === '') {
                usleep(20000);
                continue;
            }
            $kopf .= $c;
        }
        $p = strpos($kopf, "\r\n\r\n");
        $zeilen = explode("\r\n", substr($kopf, 0, $p));
        $erste = (string)array_shift($zeilen);
        if (!preg_match('#^HTTP/1\.[01] 101\b#', $erste)) {
            fclose($s);
            $this->fehler = preg_match('#^HTTP/1\.[01] (\d{3})#', $erste, $m)
                ? 'Das Gerät meldet HTTP ' . $m[1] . ' für /ws (ist das eine EHEIM-Digital-Steuerung?)'
                : 'Unbekannte Antwort des Geräts (ist das eine EHEIM-Digital-Steuerung?)';
            return false;
        }
        $accept = '';
        foreach ($zeilen as $z) {
            if (stripos($z, 'Sec-WebSocket-Accept:') === 0) {
                $accept = trim(substr($z, 21));
            }
        }
        if ($accept !== base64_encode(sha1($schluessel . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))) {
            fclose($s);
            $this->fehler = 'Unbekannte Antwort des Geräts (WebSocket-Handshake ungültig)';
            return false;
        }
        stream_set_blocking($s, false);
        $this->sock = $s;
        $this->puffer = substr($kopf, $p + 4);
        $this->teile = '';
        return true;
    }

    /** Textnachricht senden (vom Client immer maskiert). */
    public function senden(string $text): bool
    {
        if ($this->sock === null) {
            return false;
        }
        if (!$this->rahmen(0x1, $text)) {
            $this->fehler = 'Verbindung zum Filter unterbrochen (Senden nicht möglich)';
            $this->schliessen();
            return false;
        }
        return true;
    }

    /**
     * Liest alles, was ankam, und liefert die vollstaendigen Textnachrichten. Ping wird mit Pong beantwortet.
     * Ist die Verbindung danach zu (Gegenstelle schliesst, Fehler), ist verbunden() false und fehler() nennt den Grund.
     * @return list<string>
     */
    public function lesen(): array
    {
        if ($this->sock === null) {
            return [];
        }
        $zu = false;
        for ($i = 0; $i < 64; $i++) {
            $c = @fread($this->sock, 65536);
            if ($c === false) {
                $zu = true;
                break;
            }
            if ($c === '') {
                if (feof($this->sock)) {
                    $zu = true;
                }
                break;
            }
            $this->puffer .= $c;
        }
        $out = [];
        while (true) {
            $r = self::rahmenLesen($this->puffer);
            if ($r === null) {
                break;
            }
            if ($r === false) {
                $this->fehler = 'Ungültige Daten vom Filter (Verbindung getrennt)';
                $this->schliessen();
                return $out;
            }
            [$fin, $op, $daten, $laenge] = $r;
            $this->puffer = (string)substr($this->puffer, $laenge);
            if ($op === 0x9) {                       // Ping -> Pong
                $this->rahmen(0xA, $daten);
            } elseif ($op === 0x8) {                 // Close
                $this->fehler = 'Verbindung vom Filter geschlossen';
                $this->rahmen(0x8, substr($daten, 0, 2));
                $this->schliessen();
                return $out;
            } elseif ($op === 0x1 || $op === 0x0) {  // Text bzw. Fortsetzung
                $this->teile .= $daten;
                if (strlen($this->teile) > self::MAX_NACHRICHT) {
                    $this->fehler = 'Nachricht des Filters zu groß (Verbindung getrennt)';
                    $this->schliessen();
                    return $out;
                }
                if ($fin) {
                    $out[] = $this->teile;
                    $this->teile = '';
                }
            }
            // Binaerrahmen (0x2) und Pong (0xA) werden ignoriert
        }
        if ($zu) {
            $this->fehler = 'Verbindung vom Filter getrennt';
            $this->schliessen();
        }
        return $out;
    }

    public function schliessen(): void
    {
        if ($this->sock !== null) {
            @fclose($this->sock);
        }
        $this->sock = null;
        $this->puffer = '';
        $this->teile = '';
    }

    // ------------------------------------------------------------------ intern

    private function rahmen(int $op, string $daten): bool
    {
        $maske = random_bytes(4);
        $n = strlen($daten);
        $kopf = chr(0x80 | $op);
        if ($n < 126) {
            $kopf .= chr(0x80 | $n);
        } elseif ($n < 65536) {
            $kopf .= chr(0x80 | 126) . pack('n', $n);
        } else {
            $kopf .= chr(0x80 | 127) . pack('NN', 0, $n);
        }
        $roh = $kopf . $maske . ($daten ^ str_repeat($maske, (int)ceil(max(1, $n) / 4)));
        $roh = substr($roh, 0, strlen($kopf) + 4 + $n);
        // nicht blockierender Socket: kurz nachschieben, bis alles raus ist
        $ende = microtime(true) + 3.0;
        while ($roh !== '') {
            $w = @fwrite($this->sock, $roh);
            if ($w === false || microtime(true) > $ende) {
                return false;
            }
            $roh = (string)substr($roh, $w);
            if ($roh !== '' && $w === 0) {
                usleep(10000);
            }
        }
        return true;
    }

    /**
     * Einen Rahmen aus dem Puffer lesen (Server-Rahmen sind unmaskiert, maskierte werden trotzdem verstanden).
     * @return array{0:bool,1:int,2:string,3:int}|null|false  [fin, opcode, daten, verbrauchte Bytes]; null = unvollstaendig; false = ungueltig
     */
    public static function rahmenLesen(string $p)
    {
        if (strlen($p) < 2) {
            return null;
        }
        $b1 = ord($p[0]);
        $b2 = ord($p[1]);
        $n = $b2 & 0x7F;
        $o = 2;
        if ($n === 126) {
            if (strlen($p) < 4) {
                return null;
            }
            $n = unpack('n', substr($p, 2, 2))[1];
            $o = 4;
        } elseif ($n === 127) {
            if (strlen($p) < 10) {
                return null;
            }
            $hw = unpack('N2', substr($p, 2, 8));
            if ($hw[1] !== 0) {
                return false;
            }
            $n = $hw[2];
            $o = 10;
        }
        if ($n > self::MAX_NACHRICHT) {
            return false;
        }
        $maskiert = ($b2 & 0x80) !== 0;
        $maske = '';
        if ($maskiert) {
            if (strlen($p) < $o + 4) {
                return null;
            }
            $maske = substr($p, $o, 4);
            $o += 4;
        }
        if (strlen($p) < $o + $n) {
            return null;
        }
        $daten = (string)substr($p, $o, $n);
        if ($maskiert && $n > 0) {
            $daten = $daten ^ substr(str_repeat($maske, (int)ceil($n / 4)), 0, $n);
        }
        return [($b1 & 0x80) !== 0, $b1 & 0x0F, $daten, $o + $n];
    }

    /** @return array{0:string,1:int} */
    public static function hostPort(string $adresse): array
    {
        if (preg_match('/^(.+):(\d{1,5})$/', $adresse, $m)) {
            return [$m[1], (int)$m[2]];
        }
        return [$adresse, 80];
    }

    private static function verbindungsFehler(int $errno, string $errstr, string $host): string
    {
        $t = strtolower($errstr);
        if (str_contains($t, 'timed out') || str_contains($t, 'zeitüberschreitung') || $errno === 110 || $errno === 10060) {
            return 'Zeitüberschreitung: der Filter antwortet nicht (Strom, WLAN und Adresse prüfen)';
        }
        if (str_contains($t, 'getaddrinfo') || str_contains($t, 'name or service') || str_contains($t, 'no such host') || str_contains($t, 'unable to resolve')) {
            return 'Der Name des Filters lässt sich nicht auflösen (besser die IP-Adresse eintragen)';
        }
        if (str_contains($t, 'refused') || str_contains($t, 'verweigert') || $errno === 111 || $errno === 10061) {
            return 'Verbindung zum Filter nicht möglich (Adresse prüfen)';
        }
        return 'Verbindung zum Filter fehlgeschlagen (' . trim(str_replace($host, '<Adresse>', $errstr)) . ')';
    }
}
