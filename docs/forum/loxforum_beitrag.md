**Titel:** [LoxBerry-Plugin] Eheim2Lox – EHEIM professionel 5e Außenfilter per MQTT an den Miniserver

---

Hallo zusammen,

Eheim2Lox bindet den Außenfilter **EHEIM professionel 5e** (350, 450, 600T, 700) an den Miniserver an: Zustand lesen und aus Loxone steuern, **lokal im eigenen Netz**, ohne Cloud und ohne Anmeldung. Die Werte landen per **MQTT** und MQTT-Gateway als virtuelle Eingänge im Miniserver. Das Plugin ist im Beta-Status.

**Funktionen**

- Bis zu vier Filter. Das Plugin hält eine dauerhafte Verbindung zum Filter (WebSocket, wie die eigene Weboberfläche des Filters)
- **Lesen** (Standard alle 10 s): Pumpe an bzw. Wartungspause mit Restzeit, Betriebsart (Konstant, Bio, Puls, Manuell), aktueller Durchfluss in l/h, Frequenz, Drehzahl, **Verschmutzung**, Stunden bis zur Reinigung, Betriebsstunden, **Störung** (Rotor blockiert, Luft im Filter, Temperatur zu hoch), die Einstellungen von Bio und Puls, Modell, Firmware, Update-Hinweis
- **Befehle aus Loxone** mit Quittung, ab Werk **gesperrt**: Pumpe an/Wartungspause (`pumpe`), Betriebsart (`modus`), Durchfluss für Konstant, Bio Tag/Nacht und Puls hoch/tief, Beginn von Tag und Nacht, Pulszeiten, feste Drehzahl (`manuell`). `ausgefuehrt` kommt erst, wenn der Filter den neuen Wert meldet
- Es werden nur Änderungen gesendet. Lebenszeichen `eheim/status/ok|zaehler|ts`, Healthcheck (auch Störungen am Filter), automatische Updates
- **Datenschutz:** Der Filter verschickt in seinen Nachrichten auch die E-Mail-Adresse des EHEIM-Kontos, WLAN-Name, das Passwort seines eigenen Access Points sowie IP- und MAC-Adressen. Das Plugin verwirft das alles; nichts davon landet im Log oder in MQTT

**Voraussetzungen**

- LoxBerry 4.0 mit **PHP 7.4 oder neuer** (Debian 11, 12 und 13 bringen PHP 7.4 bis 8.4 mit), MQTT Gateway. Die Installation prüft PHP und bricht sonst mit einem Hinweis ab
- Der Filter hängt im WLAN des Hauses (nicht im eigenen Access-Point-Modus), am besten mit fester IP

**Installation**

1. ZIP in der Plugin-Verwaltung installieren: `https://github.com/ricten/Eheim2Lox/releases/latest/download/eheim2lox.zip`
2. Im Plugin unter Einstellungen Name und IP des Filters eintragen, Schalter „Aktiv“ einschalten, speichern.
3. Im MQTT Gateway das Abo `eheim/#` eintragen (Gateway V1 über die Abo-Datei des Plugins, **Gateway V2 von Hand**; der Reiter MQTT zeigt es).
4. Befehle bei Bedarf im Plugin freigeben. Virtueller Ausgang: `/dev/udp/<LoxBerry-IP>/11884`, Befehl z. B. `publish eheim/befehl/filter/pumpe 0`.

**Stand (Beta):** Lesen und alle Befehle sind an einem echten professionel 5e 450 (Firmware 1.0.32) geprüft. Die Modelle 350, 600T und 700 sowie US-Einheiten sind nach dem Protokoll umgesetzt, aber ungetestet. Ein Hinweis: Befehle ändern die Einstellungen im Filter wie seine eigene Oberfläche, sie bleiben dort gespeichert. `pumpe 0` ist die Wartungspause des Filters; er läuft danach von selbst wieder an. Rückmeldungen, gerade zu anderen Modellen, sind sehr willkommen.

Download, Quellcode und Doku: https://github.com/ricten/Eheim2Lox (MIT). Das Plugin ist inoffiziell und nicht von EHEIM.

Viele Grüße
Rico
