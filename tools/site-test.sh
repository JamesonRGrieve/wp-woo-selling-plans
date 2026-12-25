#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# The plugin on a throwaway WordPress, on a build runner lane, never on the desktop:
#
#   systemd-run --user --scope -p MemoryMax=<cap> -p MemorySwapMax=0 \
#     taskset -c <cores> env PORT=<first of two ports> bash tools/site-test.sh <result dir>
#
# WordPress reads the plugin from this repo, read-only and at the commit that is checked out (Git and Commits: no exports),
# with a vendor folder of its own over the repo's. WooCommerce is next to it, on MariaDB. tests/WordPress runs against it over
# HTTP, as shoppers do; shop.py there is the same file in every companion plugin. WordPress and WooCommerce come from wordpress.org;
# everything is removed at the end.
set -uo pipefail
WP_IMAGE="docker.io/library/wordpress@sha256:50ab25a2d8495c847057edad73787e26b8246c984d238090efe0cc001e93897c" # cli-php8.3
DB_IMAGE="docker.io/library/mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0"   # 11.4
WORDPRESS=7.2 WOOCOMMERCE=11.4.1
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
name="$(basename "$repo")"
result="${1:?usage: tools/site-test.sh <result dir>}"
port="${PORT:?}"
db_port=$((port + 1))
job="wp-site-$$"
store="/dev/shm/$job"
site="http://127.0.0.1:$port"
random_password() { head -c 24 /dev/urandom | base64 | tr -dc A-Za-z0-9; }
DB_PASSWORD="$(random_password)"
ADMIN_PASSWORD="$(random_password)"
export ADMIN_PASSWORD

if [ -n "$(git -C "$repo" --no-optional-locks status --porcelain)" ]; then
	echo "site-test: FAIL, $repo has uncommitted changes; it tests one commit" >&2
	exit 1
fi
mkdir -p "$result" && result="$(cd "$result" && pwd)" || exit 1
mkdir -m 700 "$store" && mkdir "$store/vendor" "$store/bin" && mkdir -p "$repo/vendor" || exit 1
plugin="/var/www/html/wp-content/plugins/$name"
mounts=(-v "$job:/var/www/html" -v "$repo:$plugin:ro" -v "$store/vendor:$plugin/vendor:ro" -v "$store/site.ini:/usr/local/etc/php/conf.d/zz-site.ini:ro")
podman() { command podman --root "$store/root" --runroot "$store/run" "$@"; }
contained() { podman run --cgroups=disabled --network host "$@"; }
cleanup() {
	contained --rm -v "$job:/var/www/html" "$WP_IMAGE" cat /var/www/html/wp-content/debug.log >"$result/debug.log" 2>/dev/null
	podman rm -f -v -t 5 "$job-web" "$job-db" >/dev/null 2>&1
	command podman unshare rm -rf "$store"
}
trap cleanup EXIT
trap 'exit 143' TERM INT

echo "memory_limit=1G" >"$store/site.ini" || exit 1 # wp starts further PHP processes, which a -d would not reach

# wp-cli without its admin mode, in which a plugin's redirect ends a command silently. The checks call it too.
cat >"$store/bin/wp" <<-WP
	#!/usr/bin/env bash
	exec podman --root "$store/root" --runroot "$store/run" run --cgroups=disabled --network host --rm -i --user 33:33 \
		${mounts[*]@Q} "$WP_IMAGE" php /usr/local/bin/wp --context=cli "\$@"
WP
chmod +x "$store/bin/wp"
wp() { "$store/bin/wp" "$@"; }

prepare() {
	contained --rm -v "$repo:/app:ro" -v "$store/vendor:/app/vendor" -w /app -e COMPOSER_IPRESOLVE=4 docker.io/library/composer:2 \
		composer install --no-dev --no-interaction --no-progress --no-scripts || return 1
	podman volume create "$job" >/dev/null || return 1
	contained -d --name "$job-db" -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD="$DB_PASSWORD" \
		-e MARIADB_RANDOM_ROOT_PASSWORD=1 "$DB_IMAGE" --bind-address=127.0.0.1 --port="$db_port" --innodb-flush-log-at-trx-commit=0 || return 1
	local deadline=$((SECONDS + 300))
	until podman exec "$job-db" mariadb -h 127.0.0.1 -P "$db_port" --protocol=tcp -uwp -p"$DB_PASSWORD" -e 'SELECT 1' wp >/dev/null 2>&1; do
		[ "$SECONDS" -lt "$deadline" ] || { podman logs --tail 40 "$job-db"; return 1; }
		sleep 2
	done
	contained --rm --user 0:0 -v "$job:/var/www/html" "$WP_IMAGE" chown -R 33:33 /var/www/html || return 1
	# Or podman makes the folders above the plugin itself, and they are root's.
	contained --rm --user 33:33 -v "$job:/var/www/html" "$WP_IMAGE" mkdir -p "$plugin" || return 1
	wp core download --version="$WORDPRESS" --quiet || return 1
	wp config create --dbname=wp --dbuser=wp --dbpass="$DB_PASSWORD" --dbhost="127.0.0.1:$db_port" --extra-php <<-'PHP' || return 1
		define('DISABLE_WP_CRON', true);
		define('WP_DEBUG', true);
		define('WP_DEBUG_LOG', true);
		define('WP_DEBUG_DISPLAY', false);
	PHP
	wp core install --url="$site" --title="Sample Shop" --admin_user=morgan --admin_password="$ADMIN_PASSWORD" \
		--admin_email=morgan@example.com --skip-email || return 1
	wp plugin install woocommerce --version="$WOOCOMMERCE" --activate || return 1
	# What else the plugin needs, as "<slug> <version>" lines; on fd 3, as wp reads stdin.
	if [ -f "$repo/tests/WordPress/plugins.txt" ]; then
		while read -r slug version <&3; do
			wp plugin install "$slug" --version="$version" --activate || return 1
		done 3<"$repo/tests/WordPress/plugins.txt"
	fi
	wp plugin activate "$name" || return 1
	wp plugin is-active "$name" || { echo "$name is not active"; return 1; }
	# WooCommerce refuses its own tables for orders when an active plugin hasn't said that it can work with them.
	wp wc hpos enable || return 1
	[ "$(wp option get woocommerce_custom_orders_table_enabled)" = yes ] || { echo "orders are still posts"; return 1; }
	contained -d --name "$job-web" --user 33:33 "${mounts[@]}" -e PHP_CLI_SERVER_WORKERS=12 "$WP_IMAGE" \
		php /usr/local/bin/wp server --host=127.0.0.1 --port="$port" || return 1
	curl -sS -o /dev/null --retry 20 --retry-delay 1 --retry-connrefused "$site/"
}

if ! prepare >"$result/prepare.log" 2>&1; then
	tail -20 "$result/prepare.log"
	echo "site-test: FAIL, the site could not be set up"
	exit 1
fi
WP="$store/bin/wp" python3 -I "$repo/tests/WordPress" "$site" 2>&1 | tee "$result/checks.log"
status="${PIPESTATUS[0]}"
echo "site-test: $([ "$status" = 0 ] && echo PASS || echo FAIL) at $(git -C "$repo" rev-parse --short HEAD), WordPress $WORDPRESS, WooCommerce $WOOCOMMERCE"
[ "$status" = 0 ]
