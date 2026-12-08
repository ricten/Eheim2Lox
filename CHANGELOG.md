# Changelog Eheim2Lox

Alle Änderungen am Plugin. Versionen nach Schema MAJOR.MINOR.PATCH (Bugfix → PATCH, Funktion → MINOR, umbenannte Topics → MAJOR).

## [0.1.2] - 2026-12-08

### Behoben
- Einstellungen: Leere Zeilen der Geräteliste waren ab Werk auf „Aktiv“ gestellt. Jetzt sind sie aus; für ein neues Gerät den Schalter einschalten.
- „Jetzt abfragen“ (Reiter Filter und Test): Die Seite bat darum, sie neu zu laden, aber Neuladen schickte das Formular noch einmal ab, und im Reiter Test gab es keine Werte zu sehen. Jetzt wartet die Seite bis zu 8 s, bis der Dienst abgefragt hat, und zeigt danach den Reiter Filter mit den neuen Werten.
- Nach „Speichern“, „Jetzt abfragen“ und „Dienst neu starten“ leitet die Seite weiter (Post/Redirect/Get): Neuladen zeigt den aktuellen Stand, statt das Formular erneut zu senden.

## [0.1.1] - 2026-12-08

### Geändert
- Alle Befehle am echten professionel 5e 450 geprüft (Bio, Konstant, Puls, Manuell, Betriebsart, Pumpe), Befund in SPEZIFIKATION.md. Am Verhalten des Plugins ändert sich nichts, die Topics bleiben gleich.
- Beschreibung von `konstant` und `manuell_stufe` korrigiert: Der Filter speichert dafür keinen eigenen Wert, sondern meldet die Sollstufe der gerade laufenden Betriebsart. Der Reiter „Filter“ zeigt Konstant und Manuell deshalb nur noch, wenn diese Betriebsart läuft.
- `laufzeit_h`: Der Zähler des Filters zählt Minuten, beginnt aber nicht beim Kauf (Beschreibung ergänzt).
- Beschreibung des Befehls `modus` präzisiert: Bio und Puls starten mit den gespeicherten Werten, Konstant und Manuell mit dem aktuellen Durchfluss.
- Doku ergänzt: Wiki-Seiten (`docs/wiki`), Text fürs LoxBerry-Wiki und Forenbeitrag.

## [0.1.0] - 2026-12-08

### Neu
- Erste Version: Außenfilter EHEIM professionel 5e (350, 450, 600T, 700) über den lokalen WebSocket der EHEIM-Digital-Steuerung, ohne Cloud und ohne Anmeldung, bis zu vier Filter.
- Dauerhafte Verbindung je Filter, Abfrage im Takt (Standard 10 s): Pumpe an/Wartungspause mit Restzeit, Betriebsart (Konstant, Bio, Puls, Manuell), aktueller Durchfluss in l/h (bzw. gal/h), Frequenz, Drehzahl in %, Verschmutzung, Stunden bis zur Reinigung, Betriebsstunden, Störung (Rotor, Luft, Temperatur), Kalibrierung, Fütterpause, die Einstellungen aller Betriebsarten, Modell, Firmware und Update-Hinweis; nur Änderungen und alle 5 Minuten alle Werte.
- Befehle aus Loxone (ab Werk gesperrt): `pumpe`, `modus`, `konstant`, `manuell`, `bio_tag`, `bio_nacht`, `bio_tagesbeginn`, `bio_nachtbeginn`, `puls_hoch`, `puls_tief`, `puls_zeit_hoch`, `puls_zeit_tief`. Jeder Befehl mit Quittung, erst `ausgefuehrt`, wenn der Filter den neuen Wert meldet; wartende Reglerwerte werden durch neuere ersetzt.
- Weboberfläche im LoxBerry Design System ohne JavaScript: Einstellungen, MQTT (mit Prüfung des Gateway-Abos), Einbindung in Loxone, Filter (Zustand und Einstellungen), Test (Selbstprüfung liest jeden Filter), Logdateien.
- `status/ok`, `status/zaehler`, `status/ts`, Healthcheck (auch Störungen am Filter), Loglevel aus der Plugin-Verwaltung, automatische Updates über `release.cfg`.
- Datenschutz: E-Mail-Adresse, Benutzername, WLAN-Daten, IP- und MAC-Adressen aus den Nachrichten des Filters werden verworfen, nie geloggt und nie gesendet.
- Läuft mit PHP 7.4, 8.2, 8.3 und 8.4 ohne Zusatzmodule; `preinstall.sh` und `preupgrade.sh` prüfen PHP.
