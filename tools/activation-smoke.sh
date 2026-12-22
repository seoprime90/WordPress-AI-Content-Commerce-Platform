#!/usr/bin/env bash
# Installs a throwaway WordPress and exercises plugin activation, including on
# versions the plugin does not support.
#
# Usage: tools/activation-smoke.sh <wordpress source dir> <supported|unsupported>
# Environment: AIW_TEST_DB_HOST, _NAME, _USER, _PASSWORD (a disposable database).
# AIW_SMOKE_WOOCOMMERCE_DIR, if set, is a WooCommerce copy to activate first (supported mode).
set -euo pipefail

src=$1
mode=$2
root=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
port=${AIW_SMOKE_PORT:-8899}
server=

cleanup() {
	if [ -n "$server" ]; then kill "$server" 2>/dev/null || true; fi
	rm -rf "$work"
}
trap cleanup EXIT

cp -r "$src/." "$work/wp"
mkdir -p "$work/wp/wp-content/plugins"
cp -r "$root/plugin" "$work/wp/wp-content/plugins/aiw-platform"
woo=${AIW_SMOKE_WOOCOMMERCE_DIR:-}
if [ -n "$woo" ]; then cp -r "$woo" "$work/wp/wp-content/plugins/woocommerce"; fi

cat > "$work/wp/wp-config.php" <<PHP
<?php
define( 'DB_NAME', '${AIW_TEST_DB_NAME}' );
define( 'DB_USER', '${AIW_TEST_DB_USER}' );
define( 'DB_PASSWORD', '${AIW_TEST_DB_PASSWORD}' );
define( 'DB_HOST', '${AIW_TEST_DB_HOST}' );
define( 'WP_HOME', 'http://127.0.0.1:${port}' );
define( 'WP_SITEURL', 'http://127.0.0.1:${port}' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '${work}/debug.log' );
define( 'WP_DEBUG_DISPLAY', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
\$table_prefix = 'smoke$$_';
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
PHP

step() { php "$root/tools/smoke/step.php" "$work/wp" "$1"; }
front() { curl --noproxy '*' -sS --fail "http://127.0.0.1:${port}/" -o "$1"; }

step install
if [ -n "$woo" ]; then step activate-woocommerce; fi
php -S "127.0.0.1:${port}" -t "$work/wp" >"$work/server.log" 2>&1 &
server=$!
for _ in $(seq 1 30); do front "$work/before.html" 2>/dev/null && break; sleep 1; done
front "$work/before.html"

if [ "$mode" = supported ]; then
	step activate
	step check-active
	front "$work/after.html"
	# WooCommerce changes its own front page over its first requests, so beside it the baseline is
	# taken again with only this plugin switched off.
	if [ -n "$woo" ]; then
		step deactivate
		front "$work/before.html"
		step activate
		front "$work/after.html"
	fi
	if cmp -s "$work/before.html" "$work/after.html"; then
		echo "  ok    front page unchanged"
	else
		echo "  FAIL  front page changed"; diff "$work/before.html" "$work/after.html" | head -20; exit 1
	fi
	step deactivate
	step activate
	step check-active
	step deactivate
	step keep-data
	step remove-data
else
	step activate-unsupported
	step check-unsupported
	front "$work/after.html"
	echo "  ok    front page still loads"
fi

if [ -f "$work/debug.log" ] && grep -E "Fatal error|aiw[-_]|before the Action Scheduler data store" "$work/debug.log"; then
	echo "  FAIL  problems in the PHP log"; exit 1
fi
echo "  ok    no fatal errors or plugin warnings logged"
