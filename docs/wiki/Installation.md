# Installation

## ZIP bauen

```bash
bash build.sh
```

Ergebnis: `eheim2lox-<version>.zip` und ein gleiches `eheim2lox.zip` ohne Version im Namen (enthält nur den Inhalt von `eheim2lox/` plus die gemeinsamen Klassen, keine Tests und keine Doku). Fertige ZIPs gibt es auf der [Release-Seite](https://github.com/ricten/Eheim2Lox/releases).

**Immer das neueste Release:** Der Link `https://github.com/ricten/Eheim2Lox/releases/latest/download/eheim2lox.zip` lädt das ZIP des jeweils letzten Releases (ohne Version im Dateinamen).

## Auf dem LoxBerry installieren

1. LoxBerry-Oberfläche → **Plugin-Verwaltung** → **Plugin installieren**.
2. ZIP hochladen und installieren. Vorher prüft die Installation, ob PHP 7.4 oder neuer da ist; sonst bricht sie mit einer Meldung im Installationslog ab. Die Installation startet den Dienst.
3. Plugin **Eheim2Lox** öffnen, Reiter **Einstellungen**: Name (z. B. `filter`) und Adresse des Filters eintragen, Schalter **Aktiv** einschalten (leere Zeilen sind ab Werk aus), **Speichern** (siehe [Konfiguration](Konfiguration.md)). Die Adresse steht in der EHEIM-Oberfläche unter den Netzwerkeinstellungen bzw. im Router.
4. Im **MQTT Gateway** das Abo `eheim/#` eintragen: Beim Gateway V1 macht das die Abo-Datei des Plugins, beim **Gateway V2** muss es von Hand unter „Abonnements“ stehen. Der Reiter **MQTT** zeigt, ob es steht.
5. Reiter **Test** → **Selbstprüfung**: liest jeden Filter einmal (nur lesend).
6. Nach kurzer Zeit erscheinen die Werte im Reiter **Filter** und unter `eheim/<filter>/…` (siehe [MQTT-Topics](MQTT-Topics.md)).

## Was die Installation einrichtet

| Teil | Ort (von LoxBerry gesetzt) |
|---|---|
| Dienst und Bibliotheken | `bin/plugins/eheim2lox/` |
| Konfiguration | `config/plugins/eheim2lox/eheim.json` (Rechte 0600) |
| Logdatei | `log/plugins/eheim2lox/eheim.log` |
| Live-Status (RAM) | `/dev/shm/eheim2lox/status.json` |
| Autostart | Daemon beim Boot (root → startet als `loxberry`) |
| Watchdog | Cronjob jede Minute startet den Dienst, falls er nicht läuft |

Das Plugin ändert nichts außerhalb seiner eigenen Ordner.

## Sicherheit und Datenschutz

- Der Filter hat keine Anmeldung. Das Plugin spricht ihn nur im eigenen Netz an (`ws://<adresse>/ws`, Port 80), nie über eine Cloud.
- Der Filter verschickt in seinen Nachrichten auch E-Mail-Adresse und Benutzername des EHEIM-Kontos, WLAN-Name, das Passwort seines Access Points sowie IP- und MAC-Adressen. Das Plugin verwirft diese Daten sofort; sie stehen nie im Log, in MQTT, in der Statusdatei oder in der Oberfläche. Die MAC des Filters hält es nur im Speicher, weil Befehle an sie adressiert werden. Die Adresse des Filters steht nicht im Log (der Name genügt).
- Das einzige Geheimnis des Plugins ist das Passwort eines optionalen eigenen MQTT-Brokers. Es steht nur in der Konfigurationsdatei (Rechte 0600) und wird nie angezeigt, geloggt oder per MQTT gesendet.
- Befehle sind ab Werk gesperrt. Ohne Befehl sendet das Plugin nur Leseanfragen (`GET_*`). Netzwerk-, Zeit- und Benutzereinstellungen, Firmware-Update und Werksreset sendet es nie.

## Update

Beim Update sichern `preupgrade.sh`/`postupgrade.sh` die **Konfiguration** und spielen sie zurück. Neue Konfigurationsschlüssel ergänzt der Dienst beim Laden automatisch mit Standardwerten. Ist PHP zu alt, bleibt die alte Version unverändert erhalten.

### Automatische Updates

Das Plugin nutzt die Update-Funktion der LoxBerry-Plugin-Verwaltung. In der `plugin.cfg` steht der Verweis auf die Datei `release.cfg` im GitHub-Repository (`ricten/Eheim2Lox`, Zweig `main`). LoxBerry prüft sie täglich.

- In der Plugin-Verwaltung lässt sich bei „Automatische Updates“ *Aus*, *Benachrichtigen* oder *Releases* wählen.
- Die `release.cfg` zeigt immer auf das ZIP der jeweils letzten Version; sie wird erst nach dem GitHub-Release angepasst.

## Deinstallation

Plugin in der Plugin-Verwaltung entfernen. Der Dienst wird beendet und `/dev/shm/eheim2lox` gelöscht.
