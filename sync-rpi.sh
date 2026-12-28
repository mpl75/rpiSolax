#!/usr/bin/env bash
#
# Jednosměrné zrcadlení lokální složky na Raspberry Pi (okamžitý deploy).
# Zdroj pravdy je LOKÁL: soubor smazaný lokálně se smaže i na Pi (rsync --delete).
# Struktura repa je 1:1 se serverem (žádné „zplošťování"), takže je to prostý mirror.
# Spouštěj odkudkoli – cesty se odvozují od umístění skriptu.
#
# Použití:
#   ./sync-rpi.sh          # ostrý sync včetně mazání osiřelých souborů na Pi
#   ./sync-rpi.sh -n       # dry-run: jen vypíše, co by se změnilo, nic nezmění
#
# Přenáší se i reálné (gitignored) configy config.json a solax.conf –
# lokál je jejich zdrojem pravdy, aby se úpravy vždy dostaly i na server.
#
# NEPŘENÁší se / NEMAže se na serveru:
#   logs/            živá data (CSV zapisují služby jako uživatel solax)
#   .git/ .claude/   metadata repa / editor
#   .DS_Store .nova  smetí macOS/editoru
#   sync-rpi.sh      tenhle skript (na Pi nemá co dělat)
#   pull-from-rpi.sh, launchd/   protisměr Pi -> Mac (běží jen na Macu)
#   logs-from-pi/    data stažená z Pi – nikdy je nenahrávat zpátky
#
# Služby se ZÁMĚRNĚ nerestartují. Když se změní solax.sh nebo systemd unita,
# je potřeba je restartovat ručně (po domluvě): sudo systemctl restart solax-logger
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HOST="rpi"                                   # alias z ~/.ssh/config
REMOTE_DIR="/var/www/html/rpiSolax"
STAGE=".deploy/rpiSolax"                     # soukromá složka michala na Pi (0700)

DRY=""
if [ "${1:-}" = "-n" ] || [ "${1:-}" = "--dry-run" ]; then
  DRY="--dry-run"
  echo "=== DRY RUN — nic se nezmění ==="
fi

# Kód na Pi patří rootovi, aplikace ho jen čte: web běží v PHP-FPM poolu „solax“
# a služby jako systémový uživatel solax. Chyba v jiné aplikaci na Pi (jiný
# uživatel) se ke kódu ani datům Solaxu nedostane a chyba v Solaxu kód nepřepíše.
#   kód (vše mimo logs/)  root:solax, adresáře 750, soubory 640, *.sh 750,
#                         kořen 751 – Apache (www-data) jím jen projde k index.php
#   config.json, solax.conf  taky 640 – tajné, čte je jen solax přes skupinu
#   logs/                 solax:solax 750 – sem jediné zapisují služby i web
#
# Dva kroky: (1) z Macu bez sudo do soukromé složky ~/.deploy/rpiSolax na Pi,
# tam se nastaví práva; (2) na Pi rsync 3.2 jako root do docrootu s --chown.
# Každý soubor vznikne jako dočasný rovnou jako root:solax se správnými právy
# a teprve na konci se všechny přejmenují na místo (--delay-updates) – ani na
# okamžik cizí vlastník, čtení pro ostatní ani napůl zapsaný soubor. (Lokální
# rsync na macOS je openrsync bez --chown, proto přes staging.)
ssh "$HOST" "install -d -m 0700 ~/.deploy ~/$STAGE"

# krok 1 běží i při dry-run – plní jen soukromý staging, ať je výpis kroku 2 pravdivý
rsync -rlh --delete --checksum \
  --exclude='.git/' \
  --exclude='.claude/' \
  --exclude='.DS_Store' \
  --exclude='.nova' \
  --exclude='/logs/' \
  --exclude='*.csv' \
  --exclude='*.csv.gz' \
  --exclude='/sync-rpi.sh' \
  --exclude='/pull-from-rpi.sh' \
  --exclude='/launchd/' \
  --exclude='/logs-from-pi/' \
  "$SCRIPT_DIR/" "$HOST:$STAGE/"

# logs/ je v kroku 2 vyloučené, takže ho --delete nikdy nesmaže
ssh "$HOST" "cd ~/$STAGE && find . -type d -exec chmod 0750 {} + && find . -type f -exec chmod 0640 {} + \
  && find . -type f -name '*.sh' -exec chmod 0750 {} + && chmod 0751 . \
  && sudo rsync -rlpogh --itemize-changes --delete --delay-updates --checksum $DRY \
     --exclude='/logs/' --chown=root:solax ~/$STAGE/ '$REMOTE_DIR/' \
  && { [ -n '$DRY' ] || sudo sh -c 'chown solax:solax $REMOTE_DIR/logs && chmod 0750 $REMOTE_DIR/logs'; }"

# Tajné configy ve stagingu nenechávat (příští sync je nahraje znovu)
ssh "$HOST" "rm -f ~/$STAGE/config.json ~/$STAGE/solax.conf"

echo
echo "Hotovo. (Pozn.: služby se nerestartovaly – při změně solax.sh / systemd uniti restartuj ručně.)"
