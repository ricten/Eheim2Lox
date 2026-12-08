# Entwicklung

## Aufbau

```
eheim2lox/               das Plugin (landet im ZIP)
  plugin.cfg             Name, Version, Autoupdate, Loglevel
  bin/eheimd.php         Dienst: hält die Verbindungen, veröffentlicht Änderungen, nimmt Befehle an
  bin/lib/               EheimConfig (Konfiguration), EheimWs (WebSocket-Client ohne Erweiterungen),
                         EheimProtokoll (Nachrichten zerlegen und bauen, Tabellen), EheimBefehle (Befehle prüfen),
                         EheimGeraet (ein Filter), EheimSteuerung (alle Filter, Warteschlange, MQTT-Werte);
                         Util, Logger, MqttClient, GatewayInfo kommen aus ../common/php
  bin/healthcheck        Healthcheck der LoxBerry-Seite
  webfrontend/htmlauth/  Weboberfläche (LoxBerry Design System, ohne JavaScript)
  daemon, cron, *.sh     Autostart, Watchdog, Installation (mit PHP-Prüfung) und Update
tests/                   Testlauf, Fake-Filter (WebSocket), Fake-Broker, Attrappen der LoxBerry-Bibliotheken
tools/make_logo.py       erzeugt Logo und Icons
docs/                    Wiki-Seiten, Text fürs LoxBerry-Wiki, Forenbeitrag
build.sh                 baut das ZIP
```

## Tests

```bash
php tests/run.php
bash tests/test_phpcheck.sh
```

Der Lauf nutzt feste Ports (18901 Fake-Broker, 18902 Fake-Filter, 18909 bleibt leer) und darf nicht parallel laufen. Er prüft:

- Konfiguration, Zerlegen und Bauen der Nachrichten mit echten Werten eines professionel 5e 450, Tabellen, Befehlsprüfung
- den WebSocket-Client und ein Gerät direkt gegen den Fake-Filter (Verbindung, Ausfall, HTTP 404, stumme Gegenstelle, mehrere Filter im EHEIM-Netz)
- den Dienst gegen Fake-Filter und Fake-Broker: Werte, nur Änderungen, Befehle mit Quittung, gesperrte Befehle, ersetzte Befehle, Ausfall und Wiederkehr
- **Datenschutz:** E-Mail, Benutzername, WLAN-Daten, IP und MAC aus den Nachrichten des Fake-Filters dürfen nirgends auftauchen (Log, MQTT, Statusdatei, Oberfläche); im Repository steht keine private Adresse und keine echte MAC
- Healthcheck, alle Reiter der Weboberfläche (ohne JavaScript), `build.sh` und ZIP

Vor jedem Release mit PHP 7.4, 8.2, 8.3 und 8.4 laufen lassen. `tests/test_phpcheck.sh` prüft die PHP-Prüfung der Installation mit vorgetäuschten PHP-Versionen.

Lokal gegen einen echten Filter (nur lesend, solange die Befehle gesperrt sind): `EHM_DEV_DIR=<Ordner mit eheim.json> EHM_DEV_MQTT=127.0.0.1:18901 php eheim2lox/bin/eheimd.php` mit dem Fake-Broker `php tests/fake_mqtt.php 18901 <Ordner>`.

## Protokoll

Siehe [SPEZIFIKATION.md](../../SPEZIFIKATION.md): WebSocket `ws://<adresse>/ws` ohne Anmeldung, Nachrichten als JSON, Befund des Befehlstests am echten Filter. Quelle ist vor allem die Weboberfläche des Filters selbst; Code wurde nicht übernommen.

## Regeln

Siehe [CLAUDE.md](../../CLAUDE.md) und die übergeordneten Konventionen: Topics `<plugin>/<gerät>/<wert>`, keine Leerzeichen, Zahlen mit Punkt, Zustände 0/1, `status/ok|zaehler|ts`, Befehle ab Werk gesperrt und mit Quittung, läuft ab PHP 7.4 ohne Zusatzmodule.

## Release

1. Version in `eheim2lox/plugin.cfg` und `eheim2lox/bin/lib/AppVersion.php` anheben, `CHANGELOG.md` ergänzen, Tests mit PHP 7.4, 8.2, 8.3 und 8.4 laufen lassen.
2. Commit ohne `release.cfg`, Push, Tag `vX.Y.Z`, `gh release create` mit `eheim2lox-X.Y.Z.zip` **und** `eheim2lox.zip`.
3. Danach `bash build.sh release-cfg`, `release.cfg` committen und pushen (löst bei Installationen mit Auto-Updates das Update aus; nur nach Rücksprache).
