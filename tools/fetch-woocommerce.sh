#!/usr/bin/env bash
# Downloads an official WooCommerce release, for tests only. Usage: fetch-woocommerce.sh <version> <plugins dir>
set -euo pipefail

zip=$(mktemp)
trap 'rm -f "$zip"' EXIT

curl -sSL --fail --retry 3 -o "$zip" "https://downloads.wordpress.org/plugin/woocommerce.$1.zip"
mkdir -p "$2"
unzip -q "$zip" -d "$2"
