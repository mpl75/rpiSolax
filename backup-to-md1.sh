#!/usr/bin/env bash
#
# Záloha naměřených dat na diskové pole Raspberry Pi (RAID5 /mnt/md1).
# Přírůstkově zrcadlí logs/ do <backupdir>/logs/ BEZ --delete:
# záloha drží vše, co kdy v logs/ bylo. Doplňuje pull-from-rpi.sh (kopie na Macu).
#
# Použití (na Pi, jako www-data – to dělá systemd/solax-backup.timer):
#   ./backup-to-md1.sh       # zálohuje nové/změněné soubory a uklidí duplicity
#   ./backup-to-md1.sh -n    # dry-run: jen vypíše, co by se zkopírovalo/smazalo
#
# Cílová složka se NEzakládá automaticky: když pole není připojené, /mnt/md1
# je prázdný adresář na SD kartě a záloha by tiše skončila tam. Proto ji
# jednou založ ručně (sudo install -d -o www-data -g www-data -m 750 …).
#
# Agregace na Pi po dni zabalí raw/D.csv na raw/D.csv.gz – v záloze by tak
# vedle sebe zůstal neúplný .csv i kompletní .csv.gz. Skript proto po kopii
# smaže D.csv, k němuž už existuje D.csv.gz (ve všech */raw/).
#
# Každý běh zapíše řádek do <backupdir>/_backup.log. Úspěšný běh navíc zapíše
# čas do logs/backup-state.json – podle něj alerts.php hlásí, že záloha neběží.
#
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
[ -f "$SCRIPT_DIR/solax.conf" ] && source "$SCRIPT_DIR/solax.conf"

SRC="${logdir:-$SCRIPT_DIR/logs}"
BACKUP_DIR="${backupdir:-/mnt/md1/rpiSolax-backup}"
DEST="$BACKUP_DIR/logs"
LOG="$BACKUP_DIR/_backup.log"
STATE="$SRC/backup-state.json"

DRY=""
if [ "${1:-}" = "-n" ] || [ "${1:-}" = "--dry-run" ]; then
  DRY="--dry-run"
fi

if [ ! -d "$BACKUP_DIR" ] || [ ! -w "$BACKUP_DIR" ]; then
  echo "backup-to-md1.sh: $BACKUP_DIR neexistuje nebo není zapisovatelný (pole nepřipojené?)" >&2
  exit 2
fi

logLine() {
  printf '%s\t%s\t%s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1" "$2" >>"$LOG"
}

[ -z "$DRY" ] && mkdir -p "$DEST"

out=$(rsync -a --itemize-changes $DRY "$SRC/" "$DEST/" 2>&1)
rc=$?
files=$(printf '%s\n' "$out" | grep -c '^>f')

[ -n "$DRY" ] && printf '%s\n' "$out" | grep '^>f'

if [ $rc -ne 0 ]; then
  printf '%s\n' "$out" >&2
  [ -z "$DRY" ] && logLine "$files" "FAIL: rsync kód $rc"
  exit 1
fi

# Úklid: syrový den už existuje jako .gz -> neúplný .csv je zbytečný.
removed=0
if [ -d "$DEST" ]; then
  while IFS= read -r gz; do
    csv="${gz%.gz}"
    [ -e "$csv" ] || continue
    if [ -n "$DRY" ]; then
      echo "smazal bych: ${csv#"$DEST"/}"
    else
      rm -f "$csv"
    fi
    removed=$((removed + 1))
  done < <(find "$DEST" -path '*/raw/*.csv.gz' -type f)
fi

if [ -n "$DRY" ]; then
  echo "DRY RUN: souborů ke zkopírování $files, duplicit ke smazání $removed"
else
  logLine "$files" "OK (smazáno duplicit $removed)"
  printf '{"lastOk": %d}\n' "$(date +%s)" >"$STATE.tmp" && mv "$STATE.tmp" "$STATE"
fi
