#!/usr/bin/env bash
# Menggabungkan frontend/src/*.js menjadi public/app.js (SPA, tanpa dependensi).
set -euo pipefail
cd "$(dirname "$0")"
{
  echo "/*! Chat AI UI — dibangun $(date -u +%Y-%m-%dT%H:%M:%SZ) dari frontend/src/. Jangan edit langsung. */"
  echo "(() => {"
  cat src/*.js
  echo "})();"
} > ../public/app.js
node --check ../public/app.js
echo "OK: public/app.js ($(wc -c < ../public/app.js) byte)"
