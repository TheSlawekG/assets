#!/usr/bin/env bash
set -euo pipefail

[[ $EUID -eq 0 ]] || { echo 'Run with sudo.' >&2; exit 1; }

echo 'Active Apache TLS virtual hosts:'
apache2ctl -S 2>&1
echo
echo 'Configured certificate directives:'
rg -n 'SSLCertificate(File|KeyFile)' /etc/apache2/sites-enabled /etc/apache2/sites-available 2>/dev/null || true
echo
echo 'Candidate certificate chains:'
find /etc/letsencrypt /etc/ssl -type f \( -name '*.pem' -o -name '*.crt' \) -print 2>/dev/null | sort || true
