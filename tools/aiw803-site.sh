#!/usr/bin/env bash
# Builds a disposable WordPress for the AIW-803 manual test against an OpenAI-compatible provider.
# Sends no generation request. Run it in your own terminal, never through an agent: it asks for the key.
#
#   tools/aiw803-site.sh        build the site
#   tools/aiw803-site.sh down   destroy it, the key included
set -euo pipefail

BASE_URL=${AIW803_BASE_URL:-https://router.bynara.id/v1}
MODEL=${AIW803_MODEL:-gpt-6-luna-free}
ADDON=https://downloads.wordpress.org/plugin/ai-provider-for-openai-compatible-servers.1.1.0.zip
ADDON_SHA256=d77d66520ff53d8e5638672fabce3e2e7848ca46e8fd955463642d7fd0c5a5a9

if [ "${1:-}" = down ]; then
	docker rm -f -v aiw803-wp aiw803-db
	docker network rm aiw803
	exit
fi

repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)

read -rsp 'Provider API key (not shown, not written to disk): ' OPENAI_COMPATIBLE_SERVERS_API_KEY
echo
[ -n "$OPENAI_COMPATIBLE_SERVERS_API_KEY" ] || { echo 'No key given.' >&2; exit 1; }
export OPENAI_COMPATIBLE_SERVERS_API_KEY

docker network create aiw803 >/dev/null
docker run -d --name aiw803-db --network aiw803 -e MARIADB_ROOT_PASSWORD=disposable -e MARIADB_DATABASE=wp mariadb:11.4 >/dev/null
# The name only: the value goes to the container from this shell's environment, not the command line.
docker run -d --name aiw803-wp --network aiw803 -e OPENAI_COMPATIBLE_SERVERS_API_KEY -e PHP_CLI_SERVER_WORKERS=4 \
	wordpress:cli-php8.2 sleep infinity >/dev/null
unset OPENAI_COMPATIBLE_SERVERS_API_KEY

git -C "$repo" archive --format=zip --prefix=aiw-platform/ HEAD:plugin |
	docker exec -i aiw803-wp sh -c 'cat > /tmp/aiw-platform.zip'

docker exec -i -e BASE_URL="$BASE_URL" -e MODEL="$MODEL" -e ADDON="$ADDON" -e ADDON_SHA256="$ADDON_SHA256" \
	aiw803-wp bash -s <<'INSIDE'
set -euo pipefail
printf '[client]\nskip-ssl\n' > ~/.my.cnf
until mariadb -haiw803-db -uroot -pdisposable -e 'select 1' >/dev/null 2>&1; do sleep 2; done

wp core download --version=7.2
wp config create --dbhost=aiw803-db --dbuser=root --dbpass=disposable --dbname=wp --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
PHP
wp core install --url=http://localhost:8000 --title=aiw803 --user=admin --admin_user=admin \
	--admin_password="$(head -c 24 /dev/urandom | base64)" --admin_email=admin@example.com --skip-email
wp rewrite structure '/%postname%/'

curl -sSfL -o /tmp/addon.zip "$ADDON"
echo "$ADDON_SHA256  /tmp/addon.zip" | sha256sum -c -
wp plugin install /tmp/addon.zip /tmp/aiw-platform.zip --activate

wp option update connectors_ai_openai_compatible_servers_base_url "$BASE_URL"
wp option update connectors_ai_openai_compatible_servers_model_mode manual
wp option update connectors_ai_openai_compatible_servers_models "$MODEL"

# A free list call, without the key: the model exists and the site can reach the provider.
curl -sSf -m 20 "$BASE_URL/models" | grep -qF "\"id\":\"$MODEL\"" || { echo "Model $MODEL is not listed." >&2; exit 1; }
INSIDE

docker exec -d aiw803-wp wp server --host=127.0.0.1 --port=8000

cat <<'NEXT'

Ready. No generation request was sent. Enter the site and continue at step 4 of the runbook:

  docker exec -it aiw803-wp bash
  SITE=http://localhost:8000; WP_USER=admin
  WP_APP=$(wp user application-password create admin aiw803 --porcelain)
NEXT
