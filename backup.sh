#!/bin/sh
# Sauvegarde de Self-hosted Startpage : copie du dossier data/ (données JSON, favicons, fonds, secret).
# Usage : ./backup.sh [dossier_de_destination]   (défaut : /var/backups/start-me)
set -eu

APP_DIR="$(cd "$(dirname "$0")" && pwd)"
DEST="${1:-/var/backups/start-me}"
STAMP="$(date +%Y-%m-%d_%H%M%S)"

mkdir -p "$DEST"
# Les fichiers de données sont remplacés de façon atomique par l'application :
# une copie à chaud est toujours cohérente. Les verrous (*.lock) sont inutiles.
tar -czf "$DEST/start-me-data_$STAMP.tar.gz" --exclude='*.lock' --exclude='*.tmp' -C "$APP_DIR" data
echo "Sauvegarde créée : $DEST/start-me-data_$STAMP.tar.gz"

# Conserve les 30 dernières sauvegardes
ls -1t "$DEST"/start-me-data_*.tar.gz 2>/dev/null | tail -n +31 | xargs -r rm -f
