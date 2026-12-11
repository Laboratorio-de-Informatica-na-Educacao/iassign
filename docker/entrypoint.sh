#!/usr/bin/env bash
# Initializes Moodle via CLI on first boot, runs pending upgrades, and starts Apache.
set -euo pipefail

WWWROOT="${MOODLE_WWWROOT:-http://localhost:8080}"
CFG="/var/www/html/config.php"
SAVED_CFG="/var/www/moodledata/.config.php"

# Detect Moodle 5.1+ /public document root layout automatically.
if [ -d /var/www/html/public ]; then
    export APACHE_DOCUMENT_ROOT=/var/www/html/public
    CLI_DIR=/var/www/html/public/admin/cli
    [ -d /var/www/html/admin/cli ] && CLI_DIR=/var/www/html/admin/cli
else
    CLI_DIR=/var/www/html/admin/cli
fi

# Wait for MariaDB on localhost inside the shared pod.
for i in $(seq 1 60); do
    php -r 'mysqli_report(MYSQLI_REPORT_OFF); exit((@new mysqli("127.0.0.1","moodle","moodlepass","moodle"))->connect_errno ? 1 : 0);' && break
    [ "${i}" -eq 60 ] && { echo "MariaDB connection timed out." >&2; exit 1; }
    sleep 2
done

mkdir -p /var/www/moodledata
chown -R www-data:www-data /var/www/moodledata

# Restore persisted config.php when reusing existing database and moodledata volumes.
if [ ! -f "${CFG}" ] && [ -f "${SAVED_CFG}" ]; then
    cp "${SAVED_CFG}" "${CFG}"
    chown www-data:www-data "${CFG}"
fi

# Install Moodle on first boot or apply pending plugin upgrades on restart.
if [ ! -f "${CFG}" ]; then
    runuser -u www-data -- php "${CLI_DIR}/install.php" \
        --non-interactive --agree-license --wwwroot="${WWWROOT}" --dataroot=/var/www/moodledata \
        --dbtype=mariadb --dbhost=127.0.0.1 --dbname=moodle --dbuser=moodle --dbpass=moodlepass \
        --fullname="iAssign Test Moodle" --shortname="iAssignTest" \
        --adminuser=admin --adminpass="Admin@1234" --adminemail="admin@example.com"
    cp "${CFG}" "${SAVED_CFG}"
    chown www-data:www-data "${SAVED_CFG}"
    runuser -u www-data -- php "${CLI_DIR}/cfg.php" --name=debug --set=32767
    runuser -u www-data -- php "${CLI_DIR}/cfg.php" --name=debugdisplay --set=1
else
    runuser -u www-data -- php "${CLI_DIR}/upgrade.php" --non-interactive
fi

exec /usr/local/bin/moodle-docker-php-entrypoint apache2-foreground
