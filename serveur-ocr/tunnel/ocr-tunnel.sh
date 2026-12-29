#!/bin/sh
# Garde ouvert le tunnel SSH vers le service OCR, sauf quand l'OCR est désactivé dans CiviCRM.
#   ocr-tunnel.sh FICHIER_ETAT <arguments de ssh…>
# CiviCRM écrit « actif » ou « arret » dans FICHIER_ETAT (case « Utiliser l'OCR »).
# Fichier absent ou illisible : le tunnel reste ouvert.
# Lancé par ocr-tunnel.service (Linux) ou fr.don-corps.ocr-tunnel.plist (Mac).
ETAT=$1
shift
PID=
SUSPENDU=

arret_demande() {
  [ "$(head -n 1 "$ETAT" 2>/dev/null)" = arret ]
}
fermer() {
  if [ -n "$PID" ]; then
    kill "$PID" 2>/dev/null
    wait "$PID" 2>/dev/null
    PID=
  fi
}
vivant() {
  # un processus terminé mais pas encore récupéré (état Z) ne compte pas
  [ -n "$PID" ] && case "$(ps -o stat= -p "$PID" 2>/dev/null)" in ''|Z*) false ;; *) true ;; esac
}
pause() {
  sleep "$1" &
  wait $!
}
trap 'fermer; exit 0' TERM INT HUP

while :; do
  if arret_demande; then
    fermer
    [ -n "$SUSPENDU" ] || echo "OCR désactivé dans CiviCRM : tunnel fermé" >&2
    SUSPENDU=1
  elif ! vivant; then
    if [ -n "$PID" ]; then
      wait "$PID" 2>/dev/null
      PID=
      echo "Tunnel interrompu, nouvel essai dans 10 s" >&2
      pause 10
      continue
    fi
    SUSPENDU=
    echo "Ouverture du tunnel" >&2
    ssh "$@" &
    PID=$!
  fi
  pause 3
done
