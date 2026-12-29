#!/bin/bash
# Fabrique l'archive du serveur OCR à installer sur Ubuntu :
#   bash construire.sh            ->  dist/ocr-don-corps-<VERSION>.tar.gz (+ .sha256)
# L'archive contient seulement ce qu'il faut installer : ni jeton, ni formulaires,
# ni fichiers téléchargés (prénoms, communes), ni caches Python.
set -euo pipefail

ICI=$(cd "$(dirname "$0")" && pwd)
VERSION=$(tr -d '[:space:]' < "$ICI/VERSION")
NOM="ocr-don-corps-$VERSION"
DIST="$ICI/dist"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$TMP/$NOM/modeles" "$TMP/$NOM/tunnel" "$DIST"
cp "$ICI"/{LISEZMOI.md,VERSION,requirements.txt,installer.sh,ocr.service,ocr_zones.py,serveur_ocr.py} "$TMP/$NOM/"
cp "$ICI"/modeles/zones_*.json "$ICI"/modeles/*.png "$TMP/$NOM/modeles/"
cp "$ICI"/tunnel/* "$TMP/$NOM/tunnel/"
chmod 755 "$TMP/$NOM/installer.sh"

# Contrôle : rien de ce qui ne doit pas partir
if find "$TMP/$NOM" \( -name 'ocr.env' -o -name '*.pdf' -o -name 'prenoms.*' -o -name 'communes_cache.json' \
     -o -name '__pycache__' -o -name 'travaux' \) | grep -q .; then
  echo "Fichier interdit dans l'archive, arrêt" >&2; exit 1
fi

tar -C "$TMP" --owner=0 --group=0 -czf "$DIST/$NOM.tar.gz" "$NOM"
(cd "$DIST" && sha256sum "$NOM.tar.gz" > "$NOM.tar.gz.sha256")
echo "$DIST/$NOM.tar.gz"
cat "$DIST/$NOM.tar.gz.sha256"
