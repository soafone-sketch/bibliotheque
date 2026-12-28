#!/bin/sh
# Prépare le dossier de données et les limites d'envoi, puis lance Apache.
set -e

MB="${MAX_UPLOAD_MB:-300}"
case "$MB" in
  ''|*[!0-9]*) echo "MAX_UPLOAD_MB doit être un nombre entier (reçu : $MB)" >&2; exit 1 ;;
esac

cat > /usr/local/etc/php/conf.d/bibliotheque.ini <<EOF
upload_max_filesize = ${MB}M
; marge pour la couverture et pour le texte remis en forme (40 Mo au plus)
post_max_size = $((MB + 50))M
memory_limit = 512M
max_execution_time = 120
max_input_time = 600
display_errors = Off
log_errors = On
expose_php = Off
EOF

for d in uploads covers reflow sessions; do
  mkdir -p "$DATA_DIR/$d"
done
# Sous Windows et sur certains partages réseau, chown est refusé : ce n'est bloquant que si l'écriture échoue.
find "$DATA_DIR" ! -user www-data -exec chown www-data:www-data {} + 2>/dev/null || true
if ! setpriv --reuid=www-data --regid=www-data --clear-groups test -w "$DATA_DIR/uploads"; then
  echo "ERREUR : le dossier des livres ($DATA_DIR) n'est pas accessible en écriture. Voir « Dépannage » dans README.md." >&2
  exit 1
fi

exec docker-php-entrypoint "$@"
