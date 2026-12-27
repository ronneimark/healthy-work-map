#!/bin/bash
# Run by .cpanel.yml after each deploy: removes from the live site folder ($1) the files listed
# in .deploy-remove - files deleted or moved in the repo, which a deploy's copy step leaves behind.
# Never removes a file still in the repo, never touches the live-data folders, refuses absolute
# paths and "..", and removes single files only (never folders).
dest="$1"
here="$(cd "$(dirname "$0")" && pwd)"
list="$here/.deploy-remove"
[ -n "$dest" ] && [ -d "$dest" ] && [ -f "$list" ] || exit 0
case "$dest" in */) ;; *) dest="$dest/";; esac
while IFS= read -r line || [ -n "$line" ]; do
  f="${line%%#*}"
  f="$(printf '%s' "$f" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"
  [ -z "$f" ] && continue
  case "$f" in /*|*..*|*'*'*|*'?'*) echo "deploy-remove: skipped unsafe entry: $f"; continue;; esac
  case "$f" in data/*|admin/private/*|admin/config.php|.git/*)
    echo "deploy-remove: skipped live-data path: $f"; continue;; esac
  if [ -e "$here/$f" ]; then echo "deploy-remove: kept (still in the repo): $f"; continue; fi
  if [ -f "$dest$f" ]; then rm -f -- "$dest$f" && echo "deploy-remove: removed $f"; fi
done < "$list"
exit 0
