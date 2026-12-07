#!/bin/bash
set -e

# If PHP is not installed, install it automatically without prompts
if ! command -v php &>/dev/null; then
    echo "PHP not found. Installing PHP 8.2..."
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" \
        php8.2-cli php8.2-sqlite3 php8.2-mysql php8.2-mbstring php8.2-curl php8.2-xml
fi

echo "Starting PHP development server on port 3000..."
exec php -S 0.0.0.0:3000 router.php
