#!/bin/bash
# Installe ou met à jour le serveur OCR de l'extension CiviCRM don_corps.
#
#   sudo bash installer.sh
#
# À lancer depuis le dossier serveur-ocr (archive ocr-don-corps-<version> décompressée).
#   code et modèles : /opt/ocr-don-corps          (root, lecture seule pour le service)
#   réglages        : /etc/ocr-don-corps/ocr.env  (root:ocr, 640 : le jeton OCR_JETON)
#   données         : /var/lib/ocr-don-corps      (ocr, 700 : formulaires en cours, prénoms, communes)
#
# Variables facultatives :
#   MODELES=/chemin   modèles de formulaires à installer (par défaut : ./modeles de ce dossier)
#   ANCIEN=/chemin    ancienne installation à reprendre (ocr.env, prenoms.zip, communes_cache.json)
#                     par défaut ~/ocr-test de la personne qui lance sudo, s'il existe
# Rien n'est supprimé : une mise à jour garde le jeton, l'environnement Python et les données.
set -euo pipefail

ICI=$(cd "$(dirname "$0")" && pwd)
CODE=/opt/ocr-don-corps
CONF=/etc/ocr-don-corps
DONNEES=/var/lib/ocr-don-corps
MODELES=${MODELES:-$ICI/modeles}
if [ -z "${ANCIEN:-}" ] && [ -n "${SUDO_USER:-}" ]; then
  ANCIEN="$(getent passwd "$SUDO_USER" | cut -d: -f6)/ocr-test"
fi
ANCIEN=${ANCIEN:-/nonexistent}

[ "$(id -u)" -eq 0 ] || { echo "À lancer avec sudo" >&2; exit 1; }
for f in ocr_zones.py serveur_ocr.py ocr.service requirements.txt VERSION; do
  [ -f "$ICI/$f" ] || { echo "Fichier manquant : $ICI/$f" >&2; exit 1; }
done
ls "$MODELES"/zones_*.json >/dev/null 2>&1 || { echo "Aucun modèle zones_*.json dans $MODELES" >&2; exit 1; }
VERSION=$(cat "$ICI/VERSION")
echo "== Serveur OCR don_corps $VERSION"

# 1. Paquets système
manque=()
command -v pdftoppm >/dev/null 2>&1 || manque+=(poppler-utils)
python3 -c "import ensurepip, venv" 2>/dev/null || manque+=(python3-venv)
command -v openssl >/dev/null 2>&1 || manque+=(openssl)
if [ ${#manque[@]} -gt 0 ]; then
  apt-get update && apt-get install -y "${manque[@]}"
fi

# 2. Compte système du service, sans shell ni mot de passe
id ocr >/dev/null 2>&1 || adduser --system --group --no-create-home --home "$DONNEES" --shell /usr/sbin/nologin ocr

# 3. Code, version et modèles (root, lisibles par le service)
install -d -m 755 "$CODE" "$CODE/modeles"
install -m 644 "$ICI/ocr_zones.py" "$ICI/serveur_ocr.py" "$ICI/VERSION" "$ICI/requirements.txt" "$CODE/"
cp -a "$MODELES/." "$CODE/modeles/"
chown -R root:root "$CODE/modeles"
find "$CODE/modeles" -type d -exec chmod 755 {} +
find "$CODE/modeles" -type f -exec chmod 644 {} +

# 4. Environnement Python du service (Python d'Ubuntu + venv, sans conda)
[ -x "$CODE/env/bin/python3" ] || python3 -m venv "$CODE/env"
"$CODE/env/bin/pip" install --quiet --upgrade pip
"$CODE/env/bin/pip" install --quiet --upgrade -r "$CODE/requirements.txt"
chmod -R go-w "$CODE/env"

# 5. Jeton : repris s'il existe, sinon créé
install -d -m 750 -o root -g ocr "$CONF"
if [ ! -f "$CONF/ocr.env" ]; then
  if [ -f "$ANCIEN/ocr.env" ]; then
    cp "$ANCIEN/ocr.env" "$CONF/ocr.env"; echo "Jeton repris de $ANCIEN/ocr.env"
  else
    echo "OCR_JETON=$(openssl rand -hex 32)" > "$CONF/ocr.env"; echo "Nouveau jeton créé"
  fi
fi
chown root:ocr "$CONF/ocr.env"; chmod 640 "$CONF/ocr.env"

# 6. Données : formulaires en cours et fichiers de référence
install -d -m 700 -o ocr -g ocr "$DONNEES" "$DONNEES/travaux" "$DONNEES/donnees"
for f in prenoms.zip prenoms.csv communes_cache.json; do
  if [ -f "$ANCIEN/$f" ] && [ ! -f "$DONNEES/donnees/$f" ]; then
    install -m 600 -o ocr -g ocr "$ANCIEN/$f" "$DONNEES/donnees/$f"
  fi
done
if [ ! -f "$DONNEES/donnees/prenoms.zip" ] && [ ! -f "$DONNEES/donnees/prenoms.csv" ]; then
  echo "== Téléchargement des fichiers de référence (prénoms, communes)"
  (cd "$CODE" && sudo -u ocr env OCR_DONNEES="$DONNEES/donnees" "$CODE/env/bin/python3" ocr_zones.py preparer modeles) \
    || echo "Fichiers de référence non téléchargés : voir LISEZMOI.md, « Données de référence »" >&2
fi

# 7. Service
install -m 644 "$ICI/ocr.service" /etc/systemd/system/ocr.service
systemctl daemon-reload
systemctl enable --quiet ocr
systemctl restart ocr
sleep 2
if ss -ltn | grep -q '127.0.0.1:8765'; then
  echo "== Service OCR $VERSION démarré sur 127.0.0.1:8765"
  echo "   Jeton à recopier dans les Réglages OCR de CiviCRM :  sudo cat $CONF/ocr.env"
else
  echo "Le service n'écoute pas : voir  journalctl -u ocr -n 50" >&2
  exit 1
fi
