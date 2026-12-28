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
REMOTE="$HOST:/var/www/html/rpiSolax/"

DRY=""
if [ "${1:-}" = "-n" ] || [ "${1:-}" = "--dry-run" ]; then
  DRY="--dry-run"
  echo "=== DRY RUN — nic se nezmění ==="
fi

# Tajné soubory drž jen pro vlastníka+skupinu (lokálně; na Pi je srovná FIX).
chmod 640 "$SCRIPT_DIR/config.json" "$SCRIPT_DIR/solax.conf" 2>/dev/null || true

# Kód na Pi patří rootovi, aplikace ho jen čte: web běží v PHP-FPM poolu „solax“
# a služby jako systémový uživatel solax. Chyba v kterékoli jiné aplikaci na Pi
# (jiný uživatel) se ke kódu ani datům Solaxu nedostane a chyba v Solaxu kód
# nepřepíše. Vzdálený rsync běží jako root a hned po něm se práva srovnají (FIX):
#   kód (vše mimo logs/)  root:solax, adresáře 750, soubory 640 (skripty 750);
#                         kořen 751 – Apache (www-data) jím jen projde k index.php,
#                         který spouští FPM pool solax; nic nečte sám
#   config.json, solax.conf  taky 640 – tajné, čte je jen solax přes skupinu;
#   logs/                 solax:solax, bez práv pro ostatní – sem jediné zapisují
#                         služby i web (CSV, stavy, logs/auth).
# Lokální rsync na macOS je openrsync (protokol 29), proto ne --chown.
rsync -avh --delete $DRY \
  --exclude='.git/' \
  --exclude='.claude/' \
  --exclude='.DS_Store' \
  --exclude='.nova' \
  --exclude='logs/' \
  --exclude='*.csv' \
  --exclude='*.csv.gz' \
  --exclude='/sync-rpi.sh' \
  --exclude='/pull-from-rpi.sh' \
  --exclude='/launchd/' \
  --exclude='/logs-from-pi/' \
  --rsync-path='sudo rsync' \
  "$SCRIPT_DIR/" "$REMOTE"

# Srovnání vlastníka a práv; logs/ patří solax a ostatní do něj nevidí
FIX='cd /var/www/html/rpiSolax &&
  find . -path ./logs -prune -o \( ! -user root -o ! -group solax \) -print0 | xargs -0r chown root:solax &&
  find . -path ./logs -prune -o -exec chmod u+rw,g=rX,o= {} + &&
  chmod 751 . &&
  chown solax:solax logs && chmod -R o= logs'
if [ -z "$DRY" ]; then
  ssh "$HOST" "sudo sh -c \"$FIX\""
else
  echo "(dry-run: práva se nesrovnávají)"
fi

echo
echo "Hotovo. (Pozn.: služby se nerestartovaly – při změně solax.sh / systemd uniti restartuj ručně.)"
