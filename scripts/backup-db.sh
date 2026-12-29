#!/usr/bin/env bash
#
# Manual database backup, taken before a deploy is pressed. Run in the app folder:
#   bash scripts/backup-db.sh
# The backup-dev CI job pipes this file over SSH (`bash -s`), so it runs with the
# server's current code, before the release is pulled.
#
# It dumps the app's own database read-only to storage/app/backups/manual-<date-time>.sql
# (mode 600), confirms the dump is complete, keeps the last five manual dumps and never
# touches the pre-migrate-*.sql dumps deploy.sh takes. The password is read from the app
# and handed to mysqldump in its environment only: never on a command line, in the log
# or in a file. Nothing from the rows is printed.
#
set -euo pipefail
umask 077

BACKUP_DIR="storage/app/backups"
KEEP=5
HEADROOM_KB=102400 # 100 MB on top of the database size

fail() {
    echo "!!! $*" >&2
    exit 1
}

test -f artisan && test -f vendor/autoload.php || fail "$(pwd -P) is not an installed app folder."
command -v mysqldump >/dev/null 2>&1 || fail "No mysqldump on this host."

# The app requires PHP 8.3+; on multi-PHP servers the default `php` may be older (as deploy.sh).
if command -v php8.3 >/dev/null 2>&1 && ! php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then
    PHPBIN="$(mktemp -d)"
    ln -s "$(command -v php8.3)" "${PHPBIN}/php"
    export PATH="${PHPBIN}:${PATH}"
fi

# The connection the app actually uses, asked from Laravel as deploy.sh does. `query` runs one
# read-only SQL statement on it; a failure prints the driver's message only (no trace, which
# could carry the connection arguments).
app_db() {
    php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        try {
            if ($argv[1] === "query") {
                echo Illuminate\Support\Facades\DB::scalar($argv[2]);
            } else {
                echo config("database.connections.".config("database.default").".{$argv[1]}") ?? "";
            }
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage().PHP_EOL);
            exit(1);
        }
    ' -- "$@"
}

DB_NAME="$(app_db database)"
DB_USER="$(app_db username)"
DB_HOST_VALUE="$(app_db host)"
DB_PORT_VALUE="$(app_db port)"
test -n "${DB_NAME}" || fail "The app has no database name configured."

# "localhost" means the unix socket to PDO, but mysqldump would go over TCP as ::1 (as deploy.sh).
TRANSPORT=(--host="${DB_HOST_VALUE}" --port="${DB_PORT_VALUE}")
if [ "${DB_HOST_VALUE}" = "localhost" ] || [ -z "${DB_HOST_VALUE}" ]; then
    TRANSPORT=(--protocol=socket)
fi

EXPECTED_TABLES="$(app_db query "select count(*) from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'")" \
    || fail "Could not reach the database ${DB_NAME} with the app's connection. Nothing was written."
DB_BYTES="$(app_db query "select coalesce(sum(data_length + index_length), 0) from information_schema.tables where table_schema = database()")" \
    || fail "Could not read the size of ${DB_NAME}. Nothing was written."

mkdir -p "${BACKUP_DIR}" 2>/dev/null || fail "Cannot create ${BACKUP_DIR}."
test -w "${BACKUP_DIR}" || fail "${BACKUP_DIR} is not writable by $(id -un)."

# The dump must not be downloadable: refuse if the folder sits under public/, or public/storage
# points at a folder that holds it (it should point at storage/app/public only).
BACKUP_REAL="$(cd "${BACKUP_DIR}" && pwd -P)"
for WEB in public public/storage; do
    if [ -d "${WEB}" ]; then
        WEB_REAL="$(cd "${WEB}" && pwd -P)"
        case "${BACKUP_REAL}/" in "${WEB_REAL}/"*) fail "${BACKUP_DIR} can be reached from the web through ${WEB}; refusing." ;; esac
    fi
done

FREE_KB="$(df -Pk "${BACKUP_DIR}" | awk 'NR == 2 { print $4 }')"
NEED_KB=$(( DB_BYTES / 1024 + HEADROOM_KB ))
[ "${FREE_KB}" -ge "${NEED_KB}" ] || fail "Only ${FREE_KB} KB free in ${BACKUP_DIR}, ${NEED_KB} KB needed (database ${DB_BYTES} bytes plus 100 MB). Nothing was written."

FILE="${BACKUP_DIR}/manual-$(date +%Y%m%d-%H%M%S).sql"
DONE=0
# Whatever stops the script before every check has passed, the partial file goes.
trap '[ "${DONE}" = 1 ] || rm -f -- "${FILE}"' EXIT
trap 'exit 1' HUP INT TERM

# A dump with GTID_PURGED set cannot be loaded back into a server that has run since.
GTID=()
if grep -q -- '--set-gtid-purged' <<< "$(mysqldump --help 2>/dev/null || true)"; then
    GTID=(--set-gtid-purged=OFF)
fi

echo "==> Dumping ${DB_NAME} to ${FILE}"
STATUS=0
MYSQL_PWD="$(app_db password)" mysqldump "${TRANSPORT[@]}" --user="${DB_USER}" \
    --single-transaction --quick --no-tablespaces ${GTID[@]+"${GTID[@]}"} \
    "${DB_NAME}" > "${FILE}" || STATUS=$?
[ "${STATUS}" = 0 ] || fail "mysqldump stopped with exit code ${STATUS}; the file was deleted."

grep -q '^-- Dump completed' <<< "$(tail -n 1 "${FILE}")" || fail "The dump does not end with '-- Dump completed'; the file was deleted."

FOUND_TABLES="$(grep -c '^CREATE TABLE ' "${FILE}" || true)"
[ "${FOUND_TABLES}" = "${EXPECTED_TABLES}" ] \
    || fail "The dump has ${FOUND_TABLES} CREATE TABLE statements, the database has ${EXPECTED_TABLES} tables; the file was deleted."

chmod 600 "${FILE}"
DONE=1

# Keep the last five manual dumps. The pre-migrate-*.sql ones are deploy.sh's and stay.
ls -1t "${BACKUP_DIR}"/manual-*.sql 2>/dev/null | tail -n +$(( KEEP + 1 )) | while IFS= read -r OLD; do
    rm -f -- "${OLD}" && echo "==> Removed old manual dump ${OLD}"
done

if command -v sha256sum >/dev/null 2>&1; then
    SHA="$(sha256sum "${FILE}" | cut -d ' ' -f 1)"
else
    SHA="$(shasum -a 256 "${FILE}" | cut -d ' ' -f 1)"
fi

FULL="${BACKUP_REAL}/$(basename "${FILE}")"
echo "==> Backup complete"
echo "    file:    ${FULL}"
echo "    size:    $(wc -c < "${FILE}" | tr -d ' ') bytes ($(du -h "${FILE}" | cut -f 1))"
echo "    sha256:  ${SHA}"
echo "    tables:  ${EXPECTED_TABLES} expected, ${FOUND_TABLES} found"
echo "    restore (asks for the database password; replaces every table that is in the dump):"
echo "      mysql ${TRANSPORT[*]} --user='${DB_USER}' -p '${DB_NAME}' < '${FULL}'"
