#!/usr/bin/env bash
# Usage : ./deploy/test.sh [start|admin|key|import|logs|stop|reset]
set -euo pipefail
cd "$(dirname "$0")"
dc() { docker compose -f compose.test.yaml "$@"; }

init() {
  mkdir -p private/secrets
  chmod 700 private; chmod 755 private/secrets
  if [ ! -f private/db.env ]; then
    pw=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
    rpw=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
    printf 'MARIADB_DATABASE=IA_communication\nMARIADB_USER=atesou\nMARIADB_PASSWORD=%s\nMARIADB_ROOT_PASSWORD=%s\n' "$pw" "$rpw" > private/db.env
    printf 'COMM_DB_HOST=db\nCOMM_DB_NAME=IA_communication\nCOMM_DB_USER=atesou\nCOMM_DB_PASSWORD=%s\nAPPDB_HOST=db\nAPPDB_USER=atesou\nAPPDB_PASSWORD=%s\n' "$pw" "$pw" > private/app.env
  fi
}

case "${1:-start}" in
  start)
    init
    dc up -d --build --wait
    # Applique la migration 002 une seule fois, y compris sur une base de test existante.
    has=$(echo "SHOW TABLES LIKE 'quick_questions'" | dc exec -T db sh -c 'mariadb -N -uroot -p"$MARIADB_ROOT_PASSWORD" IA_communication')
    [ -n "$has" ] || dc exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" IA_communication' < ../database/migrations/002_questions.sql
    echo "Prêt : http://localhost:${APP_PORT:-8081}"
    echo "Ensuite : ./deploy/test.sh admin   puis   ./deploy/test.sh key groq" ;;
  admin) dc exec web php /var/www/bin/create-admin.php ;;
  key)
    case "${2:-}" in nvidia|gemini|vaaya|groq) ;; *) echo "Usage : $0 key nvidia|gemini|vaaya|groq"; exit 1 ;; esac
    init
    read -rsp "Clé $2 (saisie masquée) : " k; echo
    printf '%s' "$k" > "private/secrets/$2"; chmod 644 "private/secrets/$2"
    echo "Clé enregistrée." ;;
  import)
    # Lit les tables de connaissances de la production et remplace la démo.
    src="${2:-mariadb-blazesql}"
    echo "Copie de DONNEES REELLES depuis $src vers la base de test."
    read -rp "Continuer ? (oui) " a; [ "$a" = oui ] || exit 1
    dump=private/import.sql
    (umask 077; docker exec "$src" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --no-create-info --complete-insert --single-transaction IA_communication knowledge_sources knowledge_records' > "$dump")
    { echo 'DELETE FROM knowledge_records; DELETE FROM knowledge_sources;'; cat "$dump"; } |
      dc exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" IA_communication'
    rm -f "$dump"
    echo "Import terminé." ;;
  logs) dc logs -f web ;;
  stop) dc down ;;
  reset) dc down -v; echo "Base de test effacée." ;;
  *) sed -n 2p test.sh; exit 1 ;;
esac
