#!/bin/bash
# $1 Temp-Name, $2 Plugin-Name, $3 Ordner, $4 Version, $5 LBHOMEDIR
# PHP-Pruefung: Das Plugin braucht PHP 7.4 oder neuer (Kommandozeile fuer den Dienst, Apache fuer die Weboberflaeche) mit json.
# Exit 2 bricht die Installation bzw. das Update ab (Exit 1 wuerde nur warnen); die Meldung steht im Installationslog.
EHM_MODS="${EHM_APACHE_MODS:-/etc/apache2/mods-enabled}"
ehm_phpbin="$(command -v php 2>/dev/null || echo /usr/bin/php)"
ehm_id="$("$ehm_phpbin" -r 'echo PHP_VERSION_ID;' 2>/dev/null)"
ehm_ver="$("$ehm_phpbin" -r 'echo PHP_VERSION;' 2>/dev/null)"
ehm_fehler=""
if ! [ "${ehm_id:-0}" -ge 70400 ] 2>/dev/null; then
  if [ -n "$ehm_ver" ]; then
    ehm_fehler="Auf der Kommandozeile laeuft PHP $ehm_ver."
  else
    ehm_fehler="Auf der Kommandozeile ist kein PHP verfuegbar."
  fi
fi
# die Erweiterung json (Nachrichten des Filters) muss geladen sein
if [ -n "$ehm_ver" ]; then
  for ehm_e in json; do
    "$ehm_phpbin" -r "exit(extension_loaded('$ehm_e') ? 0 : 1);" >/dev/null 2>&1 || ehm_fehler="$ehm_fehler Die PHP-Erweiterung $ehm_e fehlt."
  done
fi
for ehm_m in "$EHM_MODS"/php*.load; do
  [ -e "$ehm_m" ] || continue
  ehm_w="$(basename "$ehm_m" .load)"
  ehm_w="${ehm_w#php}"
  case "$ehm_w" in [0-9]*.[0-9]*) ;; *) continue ;; esac
  if [ $(( ${ehm_w%%.*} * 100 + ${ehm_w#*.} )) -lt 704 ]; then
    ehm_fehler="$ehm_fehler Der Webserver (Apache) nutzt PHP $ehm_w."
  fi
done
if [ -n "$ehm_fehler" ]; then
  echo "FEHLER: Dieses Plugin braucht PHP 7.4 oder neuer mit der Erweiterung json. $ehm_fehler"
  echo "Das Plugin wurde NICHT installiert. Auf Debian 11 und 12 liefert LoxBerry 4.0 PHP 7.4, auf Debian 13 (Trixie) PHP 8.4; ältere Systeme (Debian 10) haben nur PHP 7.3."
  echo "Anleitung zum Upgrade der Debian-Version: https://wiki.loxberry.de/installation_von_loxberry/upgrade_distribution/start"
  exit 2
fi
"$5/bin/plugins/$3/stop.sh"
mkdir -p "/tmp/$1_upgrade/config" "/tmp/$1_upgrade/data"
cp -p -r "$5/config/plugins/$3/." "/tmp/$1_upgrade/config/"
cp -p -r "$5/data/plugins/$3/."   "/tmp/$1_upgrade/data/" 2>/dev/null
exit 0
