# Vorlage für das LoxBerry-Wiki

`eheim2lox_start.txt` ist die Seite für das [LoxBerry-Wiki](https://wiki.loxberry.de/plugins/start) im **DokuWiki-Format**
(Aufbau wie die Seite des Plugins [Sonos4Loxone](https://wiki.loxberry.de/plugins/sonos4loxone/start): Plugin-Daten, Überblick,
Konfiguration, Referenz, Miniserver-Anbindung, FAQ, Changelog).

## Vor dem Einstellen anpassen

- Den Link zum Forenbeitrag in die Zeile „Diskussion“ der Plugin-Daten eintragen (steht noch auf „-“).
- Bild `plugins:eheim2lox:eheim2lox.png`: Datei `docs/logo/eheim2lox.png` im Medien-Manager des Wikis hochladen
  (Namensraum `plugins:eheim2lox`).
- Das Feld **Status** („BETA“) und **Min. LB Version** („4.0.0.0“) prüfen. Die Version steht in `eheim2lox/plugin.cfg`.
- **Release Download** muss genau **eine nackte ZIP-URL** sein (`…/releases/latest/download/eheim2lox.zip`, kein Link-Text, kein zweiter Link). Der App-Store des LoxBerry liest das Feld aus dem Wiki: steht dort etwas anderes, ist das Plugin im Shop nicht installierbar. **Min. LB Version** nur als Zahl (`4.0.0.0`); die PHP-Voraussetzung steht im Seitentext. Bei jedem Release nur **Version** und die Changelog-Tabelle nachziehen (die ZIP-URL bleibt gleich).
- Screenshots (z. B. Reiter Filter) lassen sich als `{{:plugins:eheim2lox:name.png?600|Text}}` einfügen.

## Einstellen

Die Seite gehört in den Namensraum `plugins:eheim2lox:start`. Das Anlegen und Bearbeiten im LoxBerry-Wiki setzt ein Wiki-Konto
bzw. die Freigabe durch das LoxBerry-Team voraus (Details im LoxBerry-Forum). Den Inhalt der Datei im Wiki-Editor einfügen.
