# Eheim2Lox

![Logo](../logo/eheim2lox.png)

**Eheim2Lox** ist ein LoxBerry-Plugin für den Außenfilter **EHEIM professionel 5e** (350, 450, 600T, 700). Es liest den Zustand des Filters im eigenen Netz (ohne Cloud, ohne Anmeldung), veröffentlicht ihn an den MQTT-Broker des LoxBerry und nimmt Befehle aus Loxone an. Über das LoxBerry-MQTT-Gateway gelangen die Werte als virtuelle Eingänge in den Loxone Miniserver.

> **Stand: Beta (0.1.2).** Lesen und alle Befehle sind an einem echten professionel 5e 450 (Firmware 1.0.32) geprüft. Die Modelle 350, 600T und 700 sowie US-Einheiten sind nach dem Protokoll umgesetzt, aber ungetestet. Rückmeldungen sind willkommen.

## Was kann das Plugin?

- Bis zu **vier Filter**; je Filter eine dauerhafte WebSocket-Verbindung wie die eigene Weboberfläche des Filters
- **Lesen** alle 5 bis 300 Sekunden (Standard 10): Pumpe an bzw. Wartungspause mit Restzeit, Betriebsart (Konstant, Bio, Puls, Manuell), aktueller Durchfluss, Frequenz, Drehzahl, **Verschmutzung**, Stunden bis zur Reinigung, Betriebsstunden, **Störung** (Rotor blockiert, Luft im Filter, Temperatur zu hoch), Kalibrierung, Fütterpause, die Einstellungen von Bio und Puls, Modell, Firmware, Update-Hinweis
- **Befehle aus Loxone** (ab Werk gesperrt, mit Quittung): Pumpe an/Wartungspause, Betriebsart, Durchfluss für Konstant, Bio Tag/Nacht und Puls hoch/tief, Beginn von Tag und Nacht, Pulszeiten, feste Drehzahl. `ausgefuehrt` erst, wenn der Filter den neuen Wert meldet
- Veröffentlicht nur **Änderungen** (alle 5 Minuten alle Werte); ist ein Filter nicht erreichbar, bleiben seine letzten Werte stehen
- MQTT-Broker des LoxBerry oder **eigener Broker**
- Lebenszeichen `eheim/status/ok|zaehler|ts` für die Ausfallerkennung in Loxone, Healthcheck (auch Störungen am Filter)
- Weboberfläche mit Einstellungen, MQTT-Reiter (Gateway-Abo), Topic- und Befehlstabelle, Filteransicht, Selbstprüfung und Log
- **Datenschutz:** Der Filter schickt in seinen Nachrichten auch E-Mail-Adresse und Benutzername des EHEIM-Kontos, WLAN-Name, das Passwort seines Access Points sowie IP- und MAC-Adressen. Das Plugin verwirft diese Daten; sie stehen nie im Log, in MQTT, in der Statusdatei oder in der Oberfläche

## Seiten

1. [Installation](Installation.md)
2. [Konfiguration](Konfiguration.md)
3. [MQTT-Topics](MQTT-Topics.md)
4. [Loxone-Anbindung](Loxone-Anbindung.md)
5. [Fehlersuche](Fehlersuche.md)
6. [Entwicklung](Entwicklung.md)

## Voraussetzungen

- LoxBerry ≥ 4.0 mit aktivem MQTT-Broker (Mosquitto) und MQTT-Gateway (oder eigener Broker)
- PHP ≥ 7.4 (Kommandozeile und Web), keine Zusatzmodule. Das bringt LoxBerry 4.0 auf Debian 11, 12 und 13 mit (PHP 7.4 bis 8.4). Die Installation prüft das und bricht sonst mit einem Hinweis ab
- Der Filter hängt im WLAN des Hauses (nicht im eigenen Access-Point-Modus), am besten mit fester IP

## Lizenz

MIT, siehe [LICENSE](../../LICENSE). „EHEIM“ und „professionel“ sind Marken ihrer Inhaber; dieses Plugin ist inoffiziell und nicht von EHEIM.
