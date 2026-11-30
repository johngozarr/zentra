#!/usr/bin/env bash
set +x
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

remote_private=${REMOTE_PRIVATE_DIR:-/domains/tu-dominio.example/apps/zentra}
remote_public=${REMOTE_PUBLIC_DIR:-/domains/tu-dominio.example/public_html/zentra}
site=${VERIFY_URL:-https://app.example.com}
verify_cert=${FTP_VERIFY_CERT:-no}
protect_data=${FTP_SSL_PROTECT_DATA:-yes}
dry_run=${DRY_RUN:-0}
[[ ${1:-} != --dry-run ]] || { dry_run=1; shift; }
[[ $# == 0 && $dry_run =~ ^[01]$ && $verify_cert =~ ^(yes|no)$ && $protect_data =~ ^(yes|no)$ ]] || exit 2
for dir in "$remote_private" "$remote_public"; do
    if [[ ! $dir =~ ^(/[a-zA-Z0-9_.-]+)+$ || $dir =~ (^|/)\.{1,2}(/|$) ]]; then
        echo 'Ruta FTP inválida.' >&2
        exit 2
    fi
done
if [[ $remote_private == "$remote_public" || $remote_private == "$remote_public/"* || $remote_public == "$remote_private/"* ]]; then
    echo 'Las raíces pública y privada deben estar separadas.' >&2
    exit 2
fi
[[ $site =~ ^https://[a-zA-Z0-9.-]+$ ]] || { echo 'VERIFY_URL debe ser un origen HTTPS.' >&2; exit 2; }
: "${FTP_HOST:?Falta FTP_HOST}" "${FTP_USER:?Falta FTP_USER}" "${FTP_PASS:?Falta FTP_PASS}"
[[ $FTP_HOST =~ ^[a-zA-Z0-9.-]+$ && $FTP_USER != *,* ]] || exit 2

# Keep credentials out of the environment inherited by validation and FTP processes.
deploy_host=$FTP_HOST
deploy_user=$FTP_USER
deploy_password=$FTP_PASS
unset FTP_HOST FTP_USER FTP_PASS
if [[ ${SKIP_CHECKS:-0} != 1 ]]; then
    : "${ZENTRA_TEST_DSN:?Configura una MariaDB vacía y desechable}"
    php -l config.example.php
    find app public tests -name '*.php' -exec sh -c 'for file do php -l "$file" || exit 1; done' sh {} +
    for file in public/*.js; do node --check "$file"; done
    php tests/verify.php
fi

command -v lftp >/dev/null
command -v curl >/dev/null
umask 077
temp_dir=$(mktemp -d)
commands=$temp_dir/commands
errors=$temp_dir/stderr
trap 'rm -f "$commands" "$errors"; rmdir "$temp_dir"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
: > "$commands"
chmod 600 "$commands"

# Escape lftp double-quoted arguments and reject command separators in control bytes.
lftp_quote() {
    local value=$1
    [[ ! $value =~ [[:cntrl:]] ]] || return 2
    value=${value//\\/\\\\}
    value=${value//\"/\\\"}
    value=${value//\$/\\\$}
    value=${value//\`/\\\`}
    printf '"%s"' "$value"
}

login=$(lftp_quote "$deploy_user,$deploy_password")
mirror_options='--reverse --verbose=1 --exclude-glob .DS_Store --exclude-glob .git* --exclude-glob config.php --exclude-glob .env*'
[[ $dry_run != 1 ]] || mirror_options+=' --dry-run'
{
    printf '%s\n' 'set cmd:fail-exit yes' 'set ftp:passive-mode yes' \
        'set ftp:ssl-allow yes' 'set ftp:ssl-force yes' 'set ftp:ssl-auth TLS' \
        'set net:timeout 40' 'set net:max-retries 3'
    printf 'set ftp:ssl-protect-data %s\n' "$protect_data"
    printf 'set ssl:verify-certificate %s\n' "$verify_cert"
    printf 'open -u %s -p 21 ftp://%s\n' "$login" "$deploy_host"
    if [[ $dry_run != 1 ]]; then
        printf 'mkdir -p -f "%s/app"\n' "$remote_private"
        printf 'mkdir -p -f "%s"\n' "$remote_public"
    fi
    printf 'mirror %s app %s/app\n' "$mirror_options" "$remote_private"
    printf 'mirror %s public %s\n' "$mirror_options" "$remote_public"
    printf 'bye\n'
} > "$commands"
# Only release diagnostics after masking literal and command-escaped credentials.
print_lftp_errors() {
    local diagnostic secret quoted escaped
    diagnostic=$(<"$errors")
    diagnostic=${diagnostic//"$login"/***}
    for secret in "$deploy_password" "$deploy_user" "$deploy_host"; do
        quoted=$(lftp_quote "$secret")
        escaped=${quoted#?}
        escaped=${escaped%?}
        diagnostic=${diagnostic//"$escaped"/***}
        diagnostic=${diagnostic//"$secret"/***}
    done
    if [[ -n $diagnostic ]]; then
        printf '%s\n' "$diagnostic" >&2
    fi
}

echo "FTPS en puerto 21. Simulación: $dry_run. Certificado verificado: $verify_cert. TLS de datos: $protect_data."
if lftp --norc -f "$commands" 2>"$errors"; then
    rm -f "$commands" "$errors"
else
    status=$?
    print_lftp_errors
    echo "Falló FTPS (lftp: $status). Revisa el diagnóstico anterior." >&2
    exit "$status"
fi
unset login deploy_host deploy_user deploy_password
if [[ $dry_run == 1 ]]; then
    echo 'Simulación completada. Se omitió la comprobación posterior a la publicación.'
    exit 0
fi

check_status() {
    local path=$1 expected=$2 status
    status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
        --proto '=https' --connect-timeout 10 --max-time 30 "$site$path")
    printf '%s HTTP %s\n' "$path" "$status"
    [[ $status =~ $expected ]]
}
check_status / '^200$'
check_status /config.php '^(403|404|410)$'
check_status /.htaccess '^(403|404|410)$'
