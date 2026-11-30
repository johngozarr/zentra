#!/bin/sh
set -eu

cd "$(dirname "$0")/.."
find app public tests -name '*.php' -exec sh -c '
    for file do php -l "$file" || exit 1; done
' sh {} +
node --check public/app.js
node --check public/flatpickr.min.js
node --check public/flatpickr-es.js
: "${ZENTRA_TEST_DSN:?Configura una base MariaDB vacía y desechable para publicar el paquete}"
php tests/verify.php

output=${1:-../Zentra-PHP-Hostinger.zip}
tmp=$(mktemp -d)
trap 'rm -f "$tmp/project.zip"; rmdir "$tmp"' EXIT
zip -q "$tmp/project.zip" .gitignore README.md config.example.php schema.sql migrations/*.sql app/*.php \
    public/zentra-mark.svg public/.htaccess public/index.php public/style.css public/app.js \
    public/flatpickr.min.js public/flatpickr-es.js public/flatpickr.min.css public/flatpickr-LICENSE.md
unzip -tq "$tmp/project.zip"
mv "$tmp/project.zip" "$output"
