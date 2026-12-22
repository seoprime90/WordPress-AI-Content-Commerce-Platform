#!/usr/bin/env bash
# Downloads an official WordPress release. Usage: fetch-wordpress.sh <version|latest> <target dir>
set -euo pipefail

case $1 in
	latest) url=https://wordpress.org/latest.tar.gz ;;
	*) url=https://wordpress.org/wordpress-$1.tar.gz ;;
esac

mkdir -p "$2"
curl -sSL --fail --retry 3 "$url" | tar -xz -C "$2" --strip-components=1
