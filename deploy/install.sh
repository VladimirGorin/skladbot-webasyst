#!/usr/bin/env bash
set -euo pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
root=$(realpath "${1:?Usage: install.sh WEBASYST_ROOT [--apply]}")
mode=${2:---dry-run}
[[ "$mode" == --apply || "$mode" == --dry-run ]] || exit 2
[[ -f "$root/wa.php" && -d "$root/wa-apps/shop/plugins" ]] || { echo 'Invalid Webasyst root' >&2; exit 1; }
backup=$(mktemp -d "$HOME/skladbot-backup.XXXXXXXX")
chmod 700 "$backup"
while IFS= read -r -d '' src; do
  rel=${src#"$repo/"}
  case "$rel" in
    scripts/*) dest=${rel#scripts/} ;;
    plugins/*) dest=wa-apps/shop/$rel ;;
  esac
  echo "$rel -> $root/$dest"
  if [[ "$mode" == --apply ]]; then
    if [[ -e "$root/$dest" ]]; then
      mkdir -p "$backup/$(dirname "$dest")"
      cp -p "$root/$dest" "$backup/$dest"
    fi
    mkdir -p "$root/$(dirname "$dest")"
    tmp=$(mktemp "$root/$(dirname "$dest")/.skladbot.XXXXXXXX.php")
    cp "$src" "$tmp"
    if [[ -e "$root/$dest" ]]; then chmod --reference="$root/$dest" "$tmp"; else chmod 0644 "$tmp"; fi
    mv -f "$tmp" "$root/$dest"
  fi
done < <(find "$repo/scripts" "$repo/plugins" -type f -print0)
echo "Backup directory: $backup"
