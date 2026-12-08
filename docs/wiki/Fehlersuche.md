# Fehlersuche

Zuerst im Plugin den Reiter **Test**: *Selbstprüfung* zeigt, was funktioniert (Einstellungen, PHP, eine echte Abfrage je Filter, Broker, Gateway-Abo, Dienst). Die Logdatei steht im Reiter **Logdateien**; den Loglevel stellt man in der LoxBerry-Plugin-Verwaltung ein.

| Symptom | Ursache / Lösung |
|---|---|
| Installation bricht ab: „Dieses Plugin braucht PHP 7.4 oder neuer …“ | Auf dem LoxBerry läuft ein älteres PHP (unter 7.4). Debian-Upgrade siehe [Anleitung im LoxBerry-Wiki](https://wiki.loxberry.de/installation_von_loxberry/upgrade_distribution/start) |
| „Kein Filter eingetragen und aktiviert“ / „Filter N: Name fehlt“ / „Adresse fehlt oder ist ungültig“ | Einstellungen vervollständigen; ohne sie fragt das Plugin nichts ab, `status/ok` = 0 |
| „Zeitüberschreitung: der Filter antwortet nicht (Strom, WLAN und Adresse prüfen)“ | Filter ohne Strom, nicht im WLAN oder unter einer anderen Adresse. Im Router eine feste IP vergeben |
| „Verbindung zum Filter nicht möglich (Adresse prüfen)“ | An der Adresse nimmt kein Gerät Verbindungen auf Port 80 an |
| „Der Name des Filters lässt sich nicht auflösen“ | Statt des Hostnamens die IP-Adresse eintragen |
| „Das Gerät meldet HTTP 404 für /ws“ / „Unbekannte Antwort des Geräts“ | An der Adresse ist keine EHEIM-Digital-Steuerung |
| „An dieser Adresse ist kein EHEIM professionel 5e (gefunden: …)“ | Die Adresse gehört zu einem anderen EHEIM-Gerät (z. B. Heizer); die Adresse des Filters selbst eintragen |
| „Mehrere Filter im EHEIM-Netz“ | Die Adresse des gewünschten Filters selbst eintragen |
| „Das Gerät hat keine Filterdaten geschickt“ | Das Gerät ist kein professionel 5e oder hat eine unbekannte Firmware. Bitte ein Issue mit Modell und Firmware anlegen |
| `online` = 0, Log: „Filter nicht erreichbar … Neuer Versuch in N s“ | Der Filter hat zweimal hintereinander nicht geantwortet. Das Plugin versucht es mit wachsendem Abstand (bis 60 s) weiter und meldet „Filter wieder erreichbar“ |
| Befehl: „abgelehnt: Befehle sind gesperrt“ | Im Reiter Einstellungen freigeben |
| Befehl: „abgelehnt: ungültiger Wert (…)“ | Wertebereich steht in der Klammer und in [Loxone-Anbindung](Loxone-Anbindung.md) |
| Befehl: „abgelehnt: Der Filter hat den Befehl nicht übernommen“ | Der Filter hat den neuen Wert nach 8 s nicht gemeldet. Verbindung prüfen, ob die EHEIM-App gleichzeitig etwas ändert |
| Befehl: „abgelehnt: Das Modell des Filters ist unbekannt“ | Befehle gibt es nur für professionel 5e 350, 450, 600T und 700 |
| Keine Werte in Loxone, aber in MQTT | Gateway V2: Abo `eheim/#` von Hand eintragen; der Reiter MQTT zeigt, ob es steht |
| `konstant` zeigt einen Wert, obwohl Bio läuft | Der Filter meldet die Sollstufe der laufenden Betriebsart; einen eigenen Konstant-Wert speichert er nicht |
| `durchfluss` springt kurz auf sehr hohe Werte | Beim Wechsel der Betriebsart, im Puls-Betrieb und beim Anlaufen rechnet der Filter kurz mit Übergangswerten (wie seine eigene Oberfläche). Nach einigen Sekunden stimmt der Wert wieder |
| `laufzeit_h` kleiner als erwartet | Der Zähler des Filters beginnt nicht beim Kauf; der Filter setzt ihn selbst zurück |
| In `start-error.log` steht einmal „log_db_queryid: Could not find database entry“ | Harmlos: Beim allerersten Start kennt die LoxBerry-Logbibliothek die neue Logdatei noch nicht |
