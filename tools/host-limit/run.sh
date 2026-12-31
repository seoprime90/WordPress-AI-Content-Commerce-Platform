#!/usr/bin/env bash
# FU-3: AI requests under a 30-second host limit (PHP-FPM request_terminate_timeout, 128 MB, WP-Cron,
# no object cache) with a slow local provider. Uses no real provider, key or money.
#
#   tools/host-limit/run.sh <work dir>   builds a disposable site, runs every case, removes it
set -euo pipefail

work=${1:?usage: run.sh <empty work directory>}
repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
net=aiw-limit
mkdir -p "$work"
work=$(cd "$work" && pwd)

down() {
	docker rm -f -v aiw-limit-web aiw-limit-fpm aiw-limit-ai aiw-limit-db >/dev/null 2>&1 || true
	docker network rm "$net" >/dev/null 2>&1 || true
}
down
trap down EXIT

[ -f "$work/wp/wp-settings.php" ] || "$repo/tools/fetch-wordpress.sh" 7.0 "$work/wp" >/dev/null
rm -rf "$work/wp/wp-content/plugins/aiw-platform"
mkdir -p "$work/wp/wp-content/mu-plugins" "$work/wp/wp-content/uploads"
cp -r "$repo/plugin" "$work/wp/wp-content/plugins/aiw-platform"
cp "$repo/tools/host-limit/mu-plugin.php" "$work/wp/wp-content/mu-plugins/host-limit.php"
cat > "$work/wp/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', 'wp' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'disposable' );
define( 'DB_HOST', 'aiw-limit-db' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HOME', 'http://aiw-limit-web' );
define( 'WP_SITEURL', 'http://aiw-limit-web' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
PHP
printf '[www]\nrequest_terminate_timeout = 30\nphp_admin_value[memory_limit] = 128M\npm = static\npm.max_children = 4\n' > "$work/zz-limit.conf"
cat > "$work/nginx.conf" <<'NGINX'
server {
	listen 80;
	root /var/www/html;
	index index.php;
	location / { try_files $uri /index.php?$args; }
	location ~ \.php$ {
		include fastcgi_params;
		fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
		fastcgi_read_timeout 120;
		fastcgi_pass aiw-limit-fpm:9000;
	}
}
NGINX
chmod -R a+rwX "$work"

# Internal: nothing on this network can reach the outside.
docker network create --internal "$net" >/dev/null
docker run -d --name aiw-limit-db --network "$net" -e MARIADB_ROOT_PASSWORD=disposable -e MARIADB_DATABASE=wp mariadb:11.4 >/dev/null
docker run -d --name aiw-limit-ai --network "$net" -e PHP_CLI_SERVER_WORKERS=8 -v "$repo/tools/host-limit:/srv:ro" \
	wordpress:cli-php8.2 php -S 0.0.0.0:8080 /srv/provider.php >/dev/null
docker run -d --name aiw-limit-fpm --network "$net" -v "$work/wp:/var/www/html" \
	-v "$repo/tests/fixtures/AiClient:/fixtures:ro" -v "$work/zz-limit.conf:/usr/local/etc/php-fpm.d/zz-limit.conf:ro" \
	-e AIW_FAKE_AI_BASE_URL=http://aiw-limit-ai:8080/v1 wordpress:php8.2-fpm >/dev/null
docker run -d --name aiw-limit-web --network "$net" -v "$work/wp:/var/www/html:ro" \
	-v "$work/nginx.conf:/etc/nginx/conf.d/default.conf:ro" nginx:alpine >/dev/null

until docker exec aiw-limit-db mariadb -uroot -pdisposable -e 'select 1' >/dev/null 2>&1; do sleep 2; done

wp() {
	docker run --rm -i --network "$net" --user 33:33 -v "$work/wp:/var/www/html" -v "$repo/tests/fixtures/AiClient:/fixtures:ro" \
		-e AIW_FAKE_AI_BASE_URL=http://aiw-limit-ai:8080/v1 wordpress:cli-php8.2 wp "$@"
}
sql() { docker exec aiw-limit-db mariadb -uroot -pdisposable -N -B wp -e "$1"; }
call() { docker exec aiw-limit-web curl -s -m 100 -w '\n%{http_code}' "$@"; }
delay() { docker exec aiw-limit-ai sh -c "echo '{\"list\":$1,\"reply\":$2}' > /tmp/delay.json"; }

wp core install --url=http://aiw-limit-web --title=limit --admin_user=admin --admin_password=disposable-admin --admin_email=admin@example.com --skip-email >/dev/null
wp plugin activate aiw-platform >/dev/null
pass=$(wp user application-password create admin limit --porcelain)
price='{"input":1000000,"output":1000000,"date":"2026-12-01"}'
wp option update aiw_ai_prices "{\"ai-client\":{\"aiw-fake\":{\"fake-alpha\":$price,\"fake-beta\":$price}}}" --format=json >/dev/null
wp option update aiw_ai_budgets '{"site_monthly_micros":100000000,"user_requests_per_minute":1000}' --format=json >/dev/null

policy() { # 1 or 2 models
	local models='{"adapter":"ai-client","provider":"aiw-fake","model":"fake-alpha"}'
	[ "$1" = 2 ] && models="$models,{\"adapter\":\"ai-client\",\"provider\":\"aiw-fake\",\"model\":\"fake-beta\"}"
	wp option update aiw_ai_policy "{\"global\":{\"models\":[$models]}}" --format=json >/dev/null
}

delay 0 0
call -u "admin:$pass" -H 'Content-Type: application/json' -d '{"adapter":"ai-client","provider":"aiw-fake","revision":"1"}' http://aiw-limit-web/?rest_route=/aiw/v1/ai/disclosure/acknowledge >/dev/null

echo "control: a 35 s request is killed by the host -> HTTP $(call 'http://aiw-limit-web/?aiw_sleep=35' | tail -1) (expected 502)"

failed=0
printf '%-4s %-5s %-6s %-9s %-5s %-5s %-32s %s\n' path list reply fallback http secs 'attempts (state:outcome:error)' verdict
run_case() { # path list reply models expected-attempts
	local path=$1 list=$2 reply=$3 models=$4 expected=$5 before start http=- secs new open out='' verdict=ok
	policy "$models"
	wp transient delete aiw_ai_models >/dev/null 2>&1 || true
	delay "$list" "$reply"
	before=$(sql 'SELECT COALESCE(MAX(id),0) FROM wp_aiw_ai_requests')
	start=$(date +%s)
	if [ "$path" = rest ]; then
		out=$(call -u "admin:$pass" -H 'Content-Type: application/json' -d '{"input":"hi"}' 'http://aiw-limit-web/?rest_route=/aiw/v1/ai/test-requests')
		http=$(tail -1 <<<"$out")
		secs=$(($(date +%s) - start))
		# A reply that is not ours means the host, not the plugin, ended the request.
		grep -qE '"request_uuid"|"code":"aiw_' <<<"$out" || verdict=FAIL
		[ "$secs" -lt 30 ] || verdict=FAIL
	else
		wp eval 'wp_schedule_single_event( time() - 1, "aiw_host_limit_job", array( 1 ) );'
		# wp-cron.php answers at once and works on, so wait past the host limit before looking.
		call 'http://aiw-limit-web/wp-cron.php?doing_wp_cron' >/dev/null
		sleep 32
		secs=-
	fi
	new=$(sql "SELECT COALESCE(GROUP_CONCAT(CONCAT(state,':',COALESCE(outcome,'-'),':',COALESCE(error_class,'-')) ORDER BY id),'none') FROM wp_aiw_ai_requests WHERE id > $before")
	open=$(sql "SELECT (SELECT COUNT(*) FROM wp_aiw_ai_requests WHERE state IN ('reserved','sent','unresolved') OR blocking = 1) + (SELECT COUNT(*) FROM wp_aiw_ai_counters WHERE holder_attempt_id <> 0)")
	{ [ "$open" = 0 ] && [ "$new" = "$expected" ]; } || { verdict=FAIL; }
	[ "$verdict" = ok ] || failed=1
	printf '%-4s %-5s %-6s %-9s %-5s %-5s %-32s %s\n' "$path" "$list" "$reply" "$([ "$models" = 2 ] && echo yes || echo no)" "$http" "$secs" "$new" "$verdict"
}

for path in rest cron; do
	for models in 1 2; do
		run_case "$path" 0 5 "$models" settled:succeeded:-
		for reply in 25 40; do run_case "$path" 0 "$reply" "$models" settled:failed:timeout; done
		# A model list that answers in time is used; a slower one means no model, and nothing is reserved.
		run_case "$path" 2 5 "$models" settled:succeeded:-
		for list in 25 40; do run_case "$path" "$list" 5 "$models" none; done
	done
done

exit "$failed"
