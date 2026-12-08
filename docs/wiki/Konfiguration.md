# Konfiguration

Reiter der Plugin-Oberfläche: **Einstellungen · MQTT · Einbindung in Loxone · Filter · Test · Logdateien**. Änderungen wirken ohne Neustart; jeder Reiter speichert nur seine eigenen Einstellungen. Die Oberfläche kommt ohne JavaScript aus.

## Einstellungen

| Einstellung | Standard | Beschreibung |
|---|---|---|
| Filter (bis zu 4 Zeilen) | leer | je Zeile: **aktiv**, **Name** im Topic (nur a–z, 0–9, _ und -, nicht „befehl“ oder „status“), **Adresse** (IP oder Hostname, ohne `http://`). Eine leere Zeile wird nicht gespeichert; leere Zeilen sind ab Werk nicht aktiv, für einen neuen Filter den Schalter **aktiv** einschalten |
| Abfragen alle … Sekunden | 10 | 5–300. Die Verbindung bleibt dauerhaft offen; abgefragt werden nur die Filterdaten, Firmware und Update-Hinweis alle 5 Minuten |
| Befehle freigeben | aus | erlaubt alle Befehle aus Loxone (siehe [Loxone-Anbindung](Loxone-Anbindung.md)) |

Hängen mehrere EHEIM-Geräte im EHEIM-Netz zusammen (z. B. Filter und Heizer), die Adresse des Filters selbst eintragen. Unter einer anderen Adresse nimmt das Plugin den einzigen Filter im EHEIM-Netz; bei mehreren meldet es einen Fehler.

Befehle ändern die Einstellungen im Filter wie seine eigene Weboberfläche; sie bleiben dort gespeichert. Eine Einstellung einer Betriebsart schaltet den Filter in diese Betriebsart (z. B. `bio_tag` auf Bio).

## MQTT-Broker (Reiter MQTT)

Oben zeigt ein farbiges Feld das **Gateway-Abo** (grün ab einem passenden Abo, rot nur ohne Abo).

| Einstellung | Standard | Beschreibung |
|---|---|---|
| Eigenen MQTT-Broker verwenden | aus | Aus: Broker des LoxBerry (Zugangsdaten verwaltet LoxBerry) |
| Host/IP, Port | - / 1883 | Eigener Broker (ohne TLS) |
| Benutzer, Passwort | leer | Optional; das Passwort wird nie angezeigt oder geloggt |

Mit eigenem Broker erreichen die Werte den Miniserver nur, wenn das MQTT-Gateway diesen Broker abonniert.

## Filter, Test und Logdateien

| Seite | Wirkung |
|---|---|
| Filter | je Filter: Pumpe (bzw. Wartungspause mit Restzeit), Störung, Betriebsart, Durchfluss mit Frequenz und Drehzahl, Verschmutzung als Balken, Stunden bis zur Reinigung, Betriebsstunden, die Einstellungen von Bio und Puls sowie Konstant und Manuell, wenn sie laufen (die aktive Betriebsart fett), Name, Aquarium, Firmware. „Jetzt abfragen“ stößt eine Abfrage an, wartet bis zu 8 s auf das Ergebnis und zeigt dann die neuen Werte |
| Test → Selbstprüfung | Einstellungen, PHP, je aktivem Filter eine echte Abfrage (nur lesend: verbinden, Daten abwarten, trennen), Broker, Gateway-Abo, Dienst |
| Test → Jetzt abfragen (Dienst) | Wie „Jetzt abfragen“ unter Filter, danach zeigt die Seite den Reiter Filter |
| Test → Dienst neu starten | Beendet und startet den Dienst |
| Logdateien | Die letzten Zeilen der Logdatei |

Der Loglevel wird in der LoxBerry-Plugin-Verwaltung eingestellt (Debug zeigt zusätzlich den Aufbau der Verbindung und die Art jedes Befehls, der an den Filter geht).
