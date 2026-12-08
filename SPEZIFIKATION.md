# Spezifikation Eheim2Lox

EHEIM professionel 5e (Außenfilter mit EHEIM-Digital-Steuerung im WLAN) → MQTT auf dem LoxBerry, Befehle aus Loxone zurück.

## Gerät und Quellen

- Am echten Gerät gelesen (2026-12-07): professionel 5e 450 (FILTER_DATA `version` 76), Gerätetyp 4, Firmware 1.0.32 (`revision` [1032, 1032]).
- Lokaler WebSocket `ws://<adresse>/ws` (Port 80), **keine Anmeldung**, keine Cloud nötig. Die Weboberfläche des Filters (`/`, AngularJS, `lib/allJSFiles.js`) nutzt denselben Weg.
- Protokollwissen aus der Weboberfläche des Filters selbst (`setFilterParam`, `sendStartFilter*`, `sendPumpeActive`, `getDSTTableMetric`/`getDSTTableUS`, `getFrqTable`, `updateFilterPollution`, `startHeartbeat`) und aus autinerd/eheimdigital (MIT, Grundlage der Home-Assistant-Integration `eheimdigital`). Kein Code übernommen.
- EHEIM bietet zusätzlich eine offizielle API (api.eheimdigital.com); sie wird nicht genutzt.

## Verbindung

- Nach dem Handshake schickt der Filter von sich aus, ohne Anfrage: `USRDTA`, `CLOCK`, `NET_ST`, `NET_AP`, `MESH_NETWORK`, `FILTER_DATA` (je eine Textnachricht; die Bibliotheken verarbeiten auch JSON-Listen).
- Danach schickt er etwa alle 24 s `{"title":"REQ_KEEP_ALIVE","to":"ALL"}`. Die eigene Weboberfläche beantwortet das nicht; sie fragt als Herzschlag `GET_MESH_NETWORK` und verbindet nach drei ausgebliebenen Antworten neu. Zwischen zwei gesendeten Nachrichten liegen in der Weboberfläche mindestens 100 ms.
- Anfragen haben die Form `{"title":"…","to":"<MAC des Filters>","from":"USER"}` (die Weboberfläche schickt `from` = `USER_OPT`, die Bibliothek `USER`; beides geht). Ohne `from` antwortet das Gerät auch.
- Im EHEIM-Netz (Mesh) mehrerer Geräte erreicht man alle über eines; Ziel ist die MAC aus `clientList` bzw. `from`.

## Datenschutz

Die Nachrichten enthalten Daten, die das Plugin **nie** speichert, loggt oder sendet:
- `USRDTA`: `emailAddr`, `usrName`
- `NET_ST`: `ip`, `gateway`, `stSSID` (WLAN-Name)
- `NET_AP`: `apSSID`, `apPW` (Passwort des eigenen Access Points)
- `MESH_NETWORK`: `clientList` (MAC), `clientIPList`

Die MAC des Filters braucht das Plugin als Ziel (`to`), hält sie nur im Speicher und gibt sie nirgends aus.

## FILTER_DATA (gelesen)

Beispiel vom echten Gerät (MAC ersetzt): `minFreq` 3500, `maxFreq` 7100, `maxFreqRglOff` 7600, `freq` 4800, `freqSoll` 4800, `dfs` 666, `dfsFaktor` 1390, `sollStep` 0, `rotSpeed` 28, `pumpMode` 4, `sync` "", `partnerName` "", `filterActive` 1, `runTime` 381890, `actualTime` 381890, `serviceHour` 4320, `pm_dfs_soll_high` 11, `pm_dfs_soll_low` 1, `pm_time_high` 10, `pm_time_low` 10, `nm_dfs_soll_day` 10, `nm_dfs_soll_night` 0, `end_time_night_mode` 390, `start_time_night_mode` 1150, `version` 76, `isEheim` 1, `turnOffTime` 0, `turnTimeFeeding` 0.

| Feld | Bedeutung (laut Weboberfläche des Filters) | Topic |
|---|---|---|
| `filterActive` | 1 = Pumpe läuft, 0 = Wartungspause | `pumpe` |
| `turnOffTime` | Restzeit der Pause in s (Oberfläche begrenzt auf 1800, setzt beim Ausschalten 600) | `pause_rest` |
| `pumpMode & 255` | 1 Konstant, 4 Bio (5–7 ebenfalls), 8 Puls (9 ebenfalls), 16 Manuell | `modus` 1/2/3/4 |
| `pumpMode & 0x0F00` | 512 Rotor, 768 Luft, 1280 Temperatur | `stoerung` |
| `pumpMode & 0xF000` | Kalibrierung | `kalibrierung` |
| `freq` | Frequenz in 1/100 Hz | `frequenz`, `drehzahl` (% der höchsten Stufe) |
| `freq * dfsFaktor * 60 / 10^6` | Durchfluss in l/h (bei `unit` 1 mal 0,26417 = gal/h); so rechnet die Oberfläche | `durchfluss` |
| `serviceHour` | Stunden bis zur Reinigung (von 4320 herunter); Verschmutzung = max(5, 100 − serviceHour/4320·100) | `service_h`, `verschmutzung` |
| `runTime` | Betriebszeit in Minuten (am Gerät geprüft), zählt nicht ab Kauf | `laufzeit_h` |
| `sollStep` | Sollstufe 0–14 der **laufenden** Betriebsart (am Gerät geprüft: im Bio-Modus tagsüber die Tagesstufe, nachts die Nachtstufe); einen eigenen gespeicherten Konstant-Wert meldet der Filter nicht | `konstant` (l/h) |
| `freqSoll` | Sollfrequenz der laufenden Betriebsart in 1/100 Hz (ebenso kein eigener Manuell-Wert) | `manuell_stufe` (nächste Stufe 1–15) |
| `nm_dfs_soll_day`/`_night` | Bio: Stufe am Tag/in der Nacht | `bio_tag`, `bio_nacht` (l/h) |
| `end_time_night_mode`/`start_time_night_mode` | Bio: Tagesbeginn/Nachtbeginn in Minuten | `bio_tagesbeginn`, `bio_nachtbeginn` |
| `pm_dfs_soll_high`/`_low`, `pm_time_high`/`_low` | Puls: Stufen und Dauer in s | `puls_hoch`, `puls_tief`, `puls_zeit_hoch`, `puls_zeit_tief` |
| `turnTimeFeeding` | Pause nach dem Füttern (autofeeder+) | `fuetterpause_rest` |
| `version` | Modell: 74 = 350, 76 = 450, 78 = 600T (mit `tankconfig` WITH_THERMO) bzw. 700 | `modell` |

Stufen (Index 0–14) in l/h: 350: 400…860, 450: 400, 460, 515, 565, 610, 650, 690, 730, 770, 805, 840, 875, 910, 945, 980; 600T/700: 400…1065 (Tabellen in `EheimProtokoll`). Frequenzen der manuellen Stufen 1–15: 450: 35, 38, 41, 44, 46.5, 49.5, 52.5, 55.5, 58.5, 61.5, 64.5, 67, 70, 73, 76 Hz.

Geprüft am echten Gerät um 23:55 Uhr (Nacht im Bio-Modus, Nachtstufe 0 = 400 l/h): `freq` 4800 · 1390 · 60/10⁶ = 400,3 → **400 l/h**, passt.

## USRDTA (gelesen, nur unkritische Felder)

`version` (Gerätetyp, 4 = professionel 5e), `name`, `aqName`, `revision` (Firmware, 1032 → 1.0.32), `firmwareAvailable`, `unit` (0 l/h, 1 gal/h), `tankconfig`.

## Schreiben (aus der Weboberfläche des Filters)

| Befehl im Plugin | Nachricht |
|---|---|
| `pumpe` 0/1 | `SET_FILTER_PUMP` `active` 0/1 |
| `konstant` l/h | `START_FILTER_NORMAL_MODE_WITH_COMP` `flow_rate` = Stufe 0–14 |
| `manuell` 1–15 | `START_FILTER_NORMAL_MODE_WITHOUT_COMP` `frequency` = Hz der Stufe · 100 |
| `bio_*` | `START_NOCTURNAL_MODE` `dfs_soll_day`, `dfs_soll_night`, `end_time_night_mode`, `start_time_night_mode`, `sync`, `partnerName` (unverändert zurück) |
| `puls_*` | `START_FILTER_PULSE_MODE` `time_high`, `time_low` (10–300 s, Schritt 5), `dfs_soll_high`, `dfs_soll_low` |
| `modus` | das passende `START_*` mit den im Filter gespeicherten Werten (Konstant und Manuell: mit der aktuellen Sollstufe bzw. -frequenz, der Durchfluss bleibt also zunächst gleich) |

Jede Nachricht startet die Betriebsart (wie in der Oberfläche). Das Plugin sendet nur, wenn der Zielwert nicht schon im Filter steht, fragt danach `GET_FILTER_DATA` (0,5 s, dann alle 1,5 s) und quittiert `ausgefuehrt`, sobald die Filterdaten das Ziel zeigen; nach 8 s `abgelehnt: Der Filter hat den Befehl nicht übernommen`.

Nie gesendet: Netzwerk-, Zeit- und Benutzereinstellungen, Firmware-Update (`START_FOTA`), Werksreset (`RESET_TO_DEMO_VALUES`), Einstellungen anderer EHEIM-Geräte.

## Abbildung im Plugin

- Eine dauerhafte Verbindung je Filter. Abfrage `GET_FILTER_DATA` im Intervall (Standard 10 s, 5–300 s), `GET_USRDTA` alle 5 Minuten.
- Bleibt die Antwort 5 s aus, ist das ein Fehlschlag; nach zwei Fehlschlägen in Folge `online` 0, Verbindung zu und neuer Versuch mit wachsendem Abstand bis 60 s.
- Welcher Filter: das Gerät an der Adresse, wenn es ein Filter ist (`MESH_NETWORK.from`), sonst der einzige Filter im EHEIM-Netz.

## Befehlstest am echten Filter (2026-12-08, professionel 5e 450, Firmware 1.0.32)

Mit Ricos Freigabe über den Dienst und MQTT geprüft, danach alles zurückgestellt:
- Alle Befehle funktionieren und werden in 1–4 s quittiert: `bio_tag`, `bio_nacht`, `bio_tagesbeginn`, `bio_nachtbeginn` (auch als Minuten), `modus` 1–4 (auch als Wort), `konstant`, `puls_hoch`, `puls_tief`, `puls_zeit_hoch`, `puls_zeit_tief`, `manuell`, `pumpe` 0/1. Durchflüsse werden auf die nächste Stufe gerundet (800 → 805, 450 → 460). Ungültige Werte (`manuell 20`) werden ohne Senden abgelehnt.
- Stufen über 10 nimmt der Filter an (Puls hoch Stufe 11 = 875 l/h war schon so eingestellt).
- `pumpe 0`: Pumpe steht, `turnOffTime` zählt von 600 s herunter (591, 581 …); `pumpe 1` startet sie sofort wieder in der vorherigen Betriebsart.
- `sollStep` und `freqSoll` folgen der laufenden Betriebsart (siehe Tabelle oben).
- Der berechnete Durchfluss schwankt beim Wechsel der Betriebsart, im Puls-Betrieb und kurz nach dem Anlaufen stark und lag einzeln über der höchsten Stufe (bis 1968 l/h); nach einigen Sekunden stimmt er wieder (839 l/h bei Stufe 840).
- Keine E-Mail, IP, MAC oder WLAN-Daten in Log, MQTT oder `status.json`.

## Offen (am echten Gerät noch nicht geprüft)

- Ob der Filter nach `pumpe 0` nach Ablauf der 600 s wirklich von selbst anläuft (der Zähler läuft herunter; abgewartet wurde er nicht).
- Wann der Filter `runTime` zurücksetzt. Am echten Gerät geprüft (2026-12-08): der Zähler steigt um 1 je Minute (`actualTime` gleich), also Minuten. Er stand bei 382503 (≈ 265 Tage), der Filter läuft laut Rico aber schon deutlich länger; der Zähler beginnt also nicht beim Kauf (vermutlich bei Firmware-Update oder Stromausfall neu). Die Weboberfläche zeigt den Wert nicht an.
- Die Oberfläche begrenzt beim Lesen `sollStep`, `nm_dfs_soll_*` und `pm_dfs_soll_*` auf 10, ihr Regler erlaubt aber 0–14 (Standard 14). Das Plugin erlaubt 0–14; Stufe 11 ist am Gerät geprüft, 12–14 nicht.
- Wie viele Verbindungen der Filter gleichzeitig zulässt (Plugin, Browser, App).
- Andere Modelle (350, 600T, 700), US-Einheit, EHEIM-Netz mit mehreren Geräten.
