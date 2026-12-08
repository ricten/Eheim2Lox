# MQTT-Topics

Schema `eheim/<filter>/<wert>`. Zahlen mit Punkt ohne Einheit, Zustände 0/1, nicht retained. Gesendet werden nur Änderungen und alle 5 Minuten alle Werte. `<filter>` ist der Name aus den Einstellungen (z. B. `filter`). Durchflüsse in l/h; ist der Filter auf US-Einheiten gestellt, in gal/h.

## Je Filter: `eheim/<filter>/…`

| Topic | Einheit | Bedeutung |
|---|---|---|
| `online` | 0/1 | 1 = Filter antwortet (0 erst nach zwei Fehlschlägen in Folge) |
| `pumpe` | 0/1 | 1 = Pumpe läuft, 0 = Wartungspause |
| `pause_rest` | s | Restzeit der Wartungspause (zählt von 600 herunter), danach läuft der Filter von selbst wieder an |
| `modus` | 0–4 | Betriebsart: 1 Konstant, 2 Bio (Tag/Nacht), 3 Puls, 4 Manuell, 0 unbekannt |
| `modus_text` | Text | Betriebsart als Text |
| `durchfluss` | l/h | aktueller Durchfluss, so berechnet wie in der EHEIM-Oberfläche; 0 in der Pause. Schwankt kurz nach einem Wechsel der Betriebsart, im Puls-Betrieb und beim Anlaufen stark |
| `frequenz` | Hz | aktuelle Frequenz der Pumpe |
| `drehzahl` | % | Frequenz bezogen auf die höchste Stufe |
| `verschmutzung` | % | Verschmutzung laut Filter (5–100, steigt bis zur nächsten Reinigung) |
| `service_h` | h | Stunden bis zur nächsten Reinigung (zählt von 4320 herunter) |
| `laufzeit_h` | h | Betriebsstunden laut Zähler des Filters (zählt Minuten, beginnt aber nicht beim Kauf) |
| `stoerung` | 0–9 | 0 keine, 1 Rotor blockiert, 2 Luft im Filter, 3 Temperatur zu hoch, 9 andere |
| `stoerung_text` | Text | Störung als Text |
| `kalibrierung` | 0/1 | 1 = Filter kalibriert gerade |
| `fuetterpause_rest` | s | Restzeit der Pause nach dem Füttern (mit autofeeder+) |
| `konstant` | l/h | Sollwert der **laufenden** Betriebsart als Durchfluss. Der Filter speichert für Konstant keinen eigenen Wert; nur bei `modus` 1 ist das der Konstant-Wert |
| `manuell_stufe` | 1–15 | Sollfrequenz der laufenden Betriebsart als Stufe (nächstliegende); nur bei `modus` 4 ist das die Manuell-Stufe |
| `bio_tag` | l/h | Bio: Durchfluss am Tag |
| `bio_nacht` | l/h | Bio: Durchfluss in der Nacht |
| `bio_tagesbeginn` | min | Bio: Beginn des Tages in Minuten seit Mitternacht |
| `bio_nachtbeginn` | min | Bio: Beginn der Nacht in Minuten seit Mitternacht |
| `puls_hoch` | l/h | Puls: hoher Durchfluss |
| `puls_tief` | l/h | Puls: niedriger Durchfluss |
| `puls_zeit_hoch` | s | Puls: Dauer des hohen Durchflusses |
| `puls_zeit_tief` | s | Puls: Dauer des niedrigen Durchflusses |
| `modell` | Text | Modell, z. B. `professionel 5e 450` |
| `firmware` | Text | Firmware des Filters |
| `update` | 0/1 | 1 = neue Firmware verfügbar |

## Weitere

| Topic | Bedeutung |
|---|---|
| `eheim/status/ok` | 1 = alle Filter erreichbar und Einstellungen vollständig; der Broker setzt 0, wenn der Dienst abbricht. Eine Störung am Filter macht `status/ok` nicht 0 (dafür gibt es `stoerung`) |
| `eheim/status/zaehler` | Lebenszeichen 0–999, zählt alle 10 s |
| `eheim/status/ts` | Zeitstempel des letzten Lebenszeichens |
| `eheim/befehl/<filter>/<befehl>` | Eingang für Befehle (siehe [Loxone-Anbindung](Loxone-Anbindung.md)), Quittung unter `…/quittung` |

Ist ein Filter nicht erreichbar, bleiben seine letzten Werte stehen; `…/online` und `status/ok` werden 0.
