# Loxone-Anbindung

## MQTT-Gateway

Das Abonnement `eheim/#` trägt das Plugin nur beim **Gateway V1** selbst ein. Das **Gateway V2** liest die Abo-Datei von Plugins nicht: Dort `eheim/#` **von Hand** im MQTT Gateway unter Abonnements eintragen (das Plugin prüft es im Reiter MQTT). `eheim/status/ok` und `eheim/status/zaehler` im Gateway auf **No Cache** stellen.

## Virtuelle Eingänge

Das Gateway ersetzt `/` durch `_`: `eheim/filter/durchfluss` wird zu `eheim_filter_durchfluss`. Die Tabelle aller Eingänge zeigt das Plugin im Reiter *Einbindung in Loxone*.

| Eingang | Bedeutung |
|---|---|
| `eheim_filter_online` | 1 = Filter erreichbar |
| `eheim_filter_pumpe` | 1 = Pumpe läuft, 0 = Wartungspause |
| `eheim_filter_modus` | 1 Konstant, 2 Bio, 3 Puls, 4 Manuell |
| `eheim_filter_durchfluss` | aktueller Durchfluss in l/h |
| `eheim_filter_verschmutzung` | Verschmutzung in % |
| `eheim_filter_stoerung` | 0 = keine Störung |
| `eheim_filter_modus_text`, `…_stoerung_text`, `…_modell`, `…_firmware` | als **virtuelle Texteingänge** anlegen |
| `eheim_status_ok` | 1 = alle Filter erreichbar |
| `eheim_status_zaehler` | Lebenszeichen für die Ausfallerkennung |

Ideen: bei `…_stoerung` größer 0 eine Meldung senden; bei `…_verschmutzung` über 80 % an die Reinigung erinnern; den Durchfluss für Logik glätten, weil er beim Wechsel der Betriebsart und im Puls-Betrieb kurz stark schwankt. Keine Leerzeichen in Namen verwenden.

## Befehle

Ab Werk gesperrt, im Reiter *Einstellungen* freizugeben. Virtueller Ausgang: Adresse `/dev/udp/<LoxBerry-IP>/<UDP-Port>` (Standard 11884, steht im Plugin im Reiter „Einbindung in Loxone“), Befehl bei EIN `publish eheim/befehl/<filter>/<befehl> <wert>` (ohne HTTP-Header/Body, Trennzeichen leer). Für einen Wert aus Loxone `<v>` einsetzen, z. B. `publish eheim/befehl/filter/bio_tag <v>`.

| Befehl | Wert | Wirkung |
|---|---|---|
| `pumpe` | 0 / 1 | 1 = Pumpe an, 0 = Wartungspause (der Filter zählt 10 Minuten herunter, `pause_rest`, und läuft dann laut EHEIM von selbst wieder an; `pumpe 1` startet ihn früher) |
| `modus` | 1–4 oder `konstant`, `bio`, `puls`, `manuell` | Betriebsart wechseln. Bio und Puls mit den im Filter gespeicherten Werten, Konstant und Manuell mit dem aktuellen Durchfluss |
| `konstant` | l/h | konstanter Durchfluss, schaltet auf Konstant |
| `manuell` | 1–15 | feste Drehzahl-Stufe, schaltet auf Manuell |
| `bio_tag`, `bio_nacht` | l/h | Durchfluss am Tag bzw. in der Nacht, schaltet auf Bio |
| `bio_tagesbeginn`, `bio_nachtbeginn` | HH:MM oder Minuten 0–1439 | Beginn von Tag bzw. Nacht, schaltet auf Bio (beide dürfen nicht gleich sein) |
| `puls_hoch`, `puls_tief` | l/h | hoher bzw. niedriger Durchfluss, schaltet auf Puls |
| `puls_zeit_hoch`, `puls_zeit_tief` | 10–300 s | Dauer, auf 5 s gerundet, schaltet auf Puls |

Durchflüsse wählt der Filter in 15 festen Stufen (beim 450 von 400 bis 980 l/h); das Plugin nimmt die nächstliegende (z. B. 800 → 805). Die Einstellungen bleiben im Filter gespeichert, wie bei seiner eigenen Oberfläche.

**Quittung:** Unter `eheim/befehl/<filter>/<befehl>/quittung` meldet das Plugin zuerst `angenommen` und dann `ausgefuehrt` oder `abgelehnt: <Grund>` (nie retained). `ausgefuehrt` kommt erst, wenn der Filter den neuen Wert meldet (am echten Filter nach 1–4 s); steht der Wert schon im Filter, wird nichts gesendet. Gründe für `abgelehnt`: gesperrt, unbekannter Filter, ungültiger Wert, Filter nicht erreichbar, Filter hat den Wert nach 8 s nicht übernommen, durch neueren Befehl ersetzt.

Je Filter und Befehl wartet höchstens einer; ein neuerer gleichen Namens ersetzt einen noch wartenden (gut für Regler). Zwischen zwei Befehlen an denselben Filter liegt mindestens 1 s.
