# Eheim2Lox

LoxBerry-Plugin für den Außenfilter **EHEIM professionel 5e** (350, 450, 600T, 700): Zustand lesen und aus Loxone steuern, lokal über das eigene Netz (ohne Cloud, ohne Anmeldung), Werte per MQTT an den Miniserver.

<img src="docs/logo/eheim2lox.png" width="160" alt="Eheim2Lox">

**Version 0.1.1 (Beta).** Lesen und alle Befehle am echten Gerät geprüft (professionel 5e 450, Firmware 1.0.32), siehe [SPEZIFIKATION.md](SPEZIFIKATION.md).

## Was es kann

- Bis zu vier Filter. Das Plugin hält eine dauerhafte Verbindung zum Filter, wie dessen eigene Weboberfläche.
- **Lesen** (Standard alle 10 s):
  - Pumpe an bzw. Wartungspause mit Restzeit.
  - Betriebsart (Konstant, Bio, Puls, Manuell).
  - Aktueller Durchfluss in l/h, Frequenz, Drehzahl.
  - Verschmutzung, Stunden bis zur Reinigung, Betriebsstunden.
  - Störung (Rotor, Luft, Temperatur), Kalibrierung.
  - Alle Einstellungen der Betriebsarten, Modell, Firmware, Update-Hinweis.
- **Befehle aus Loxone**, ab Werk gesperrt:
  - `pumpe`: 1 = an, 0 = Wartungspause (der Filter läuft danach von selbst wieder an).
  - `modus`: Betriebsart wechseln.
  - Durchfluss und Zeiten der Betriebsarten: `konstant`, `manuell`, `bio_tag`, `bio_nacht`, `bio_tagesbeginn`, `bio_nachtbeginn`, `puls_hoch`, `puls_tief`, `puls_zeit_hoch`, `puls_zeit_tief`.
  - Jeder Befehl wird quittiert: erst `angenommen`, dann `ausgefuehrt` oder `abgelehnt: <Grund>`. `ausgefuehrt` kommt erst, wenn der Filter den neuen Wert meldet.
- **Weboberfläche** im LoxBerry Design System mit den Reitern Einstellungen, MQTT, Einbindung in Loxone (alle Topics), Filter, Test und Logdateien.
- Dazu Healthcheck, Loglevel aus der Plugin-Verwaltung und automatische Updates.

Der Filter verschickt in seinen Nachrichten auch die E-Mail-Adresse des Kontos, die WLAN-Daten und IP-/MAC-Adressen. Das Plugin verwirft diese Daten, schreibt sie nie ins Log und sendet sie nie per MQTT.

## Topics (Auszug)

| Topic | Wert |
|---|---|
| `eheim/<filter>/online`, `pumpe` | 0/1 |
| `eheim/<filter>/modus`, `modus_text` | 1 Konstant, 2 Bio, 3 Puls, 4 Manuell |
| `eheim/<filter>/durchfluss` | l/h |
| `eheim/<filter>/verschmutzung` | % |
| `eheim/<filter>/stoerung` | 0 keine, 1 Rotor, 2 Luft, 3 Temperatur |
| `eheim/<filter>/bio_tag`, `bio_nacht` | l/h |
| `eheim/status/ok`, `zaehler`, `ts` | Lebenszeichen |
| `eheim/befehl/<filter>/<befehl>` | Befehl, Quittung unter `…/quittung` |

Die vollständige Liste steht im Plugin unter „Einbindung in Loxone“. Einen virtuellen Ausgang in Loxone legst du so an:
- Adresse: `/dev/udp/<LoxBerry-IP>/11884`
- Befehl: `publish eheim/befehl/filter/pumpe 1`

## Voraussetzungen

- LoxBerry 4.x mit MQTT Gateway. Im Gateway muss das Abo `eheim/#` eingetragen sein; die Oberfläche prüft das.
- PHP 7.4, 8.2, 8.3 oder 8.4.
- Der Filter hängt im WLAN des Hauses, nicht im eigenen Access-Point-Modus. Am besten bekommt er eine feste IP.

## Entwicklung

- Tests: `php tests/run.php` (Unit, Fake-Filter, Ende-zu-Ende mit Fake-Broker, Healthcheck, Oberfläche, Build) und `bash tests/test_phpcheck.sh`.
- Bauen: `bash build.sh` erzeugt `eheim2lox-<version>.zip` und `eheim2lox.zip`.
- Protokoll und Befunde stehen in [SPEZIFIKATION.md](SPEZIFIKATION.md), die Regeln in [CLAUDE.md](CLAUDE.md).
- Ausführliche Doku: [docs/wiki](docs/wiki/Home.md) (Installation, Konfiguration, Topics, Loxone, Fehlersuche), Text fürs LoxBerry-Wiki in [docs/loxberry-wiki](docs/loxberry-wiki/), Forenbeitrag in [docs/forum](docs/forum/loxforum_beitrag.md).

Nicht von EHEIM. „EHEIM“ und „professionel“ sind Marken ihrer Inhaber.

Lizenz: MIT.
