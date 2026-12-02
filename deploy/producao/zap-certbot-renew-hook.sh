#!/bin/sh
# Certbot deploy hook exclusivo do Kora Zap: não recarrega por certificados alheios.
set -eu
[ "${RENEWED_LINEAGE:-}" = /etc/letsencrypt/live/zap.kazakora.com ] || exit 0
/usr/sbin/nginx -t
/bin/systemctl reload nginx
