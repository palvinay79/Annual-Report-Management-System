#!/bin/bash
set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOCAL_BIN_DIR="$SCRIPT_DIR/.local/bin"
LOCAL_PHP="$LOCAL_BIN_DIR/php"

if command -v php &>/dev/null; then
    PHP_BIN="$(command -v php)"
elif [ -x "$LOCAL_PHP" ]; then
    PHP_BIN="$LOCAL_PHP"
elif [ "$(id -u)" -eq 0 ] && command -v apt-get &>/dev/null; then
    echo "PHP not found. Installing PHP 8.2..."
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" \
        php8.2-cli php8.2-sqlite3 php8.2-mysql php8.2-mbstring php8.2-curl php8.2-xml
    PHP_BIN="$(command -v php)"
else
    echo "PHP not found and running without root. Installing portable static PHP 8.2 CLI..."
    ARCH="$(uname -m)"
    case "$ARCH" in
        x86_64|amd64) STATIC_ARCH="x86_64" ;;
        aarch64|arm64) STATIC_ARCH="aarch64" ;;
        *)
            echo "Unsupported architecture: $ARCH" >&2
            exit 1
            ;;
    esac
    mkdir -p "$LOCAL_BIN_DIR"
    curl -fSL --max-time 120 \
        "https://dl.static-php.dev/static-php-cli/bulk/php-8.2.32-cli-linux-${STATIC_ARCH}.tar.gz" \
        | tar -xz -C "$LOCAL_BIN_DIR"
    chmod +x "$LOCAL_PHP"
    PHP_BIN="$LOCAL_PHP"
fi

echo "Starting PHP development server on port 3000 using $PHP_BIN..."
exec "$PHP_BIN" -S 0.0.0.0:3000 "$SCRIPT_DIR/router.php"
