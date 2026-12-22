#!/usr/bin/env bash
# Waits until the test database accepts connections.
set -euo pipefail

for _ in $(seq 1 60); do
	if php -r 'mysqli_report(MYSQLI_REPORT_OFF); $p = explode(":", getenv("AIW_TEST_DB_HOST")); exit(@mysqli_connect($p[0], getenv("AIW_TEST_DB_USER"), getenv("AIW_TEST_DB_PASSWORD"), getenv("AIW_TEST_DB_NAME"), (int) ($p[1] ?? 3306)) ? 0 : 1);'; then
		exit 0
	fi
	sleep 2
done
echo "Database did not become ready" >&2
exit 1
