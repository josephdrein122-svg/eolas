#!/bin/bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"

PHP="${HERD_PHP:-$HOME/.config/herd-lite/bin/php}"
PORT="${PORT:-8101}"

if [[ ! -x "$PHP" ]]; then
  echo "Could not find PHP at: $PHP"
  exit 1
fi

if [[ ! -f "public/build/manifest.json" ]]; then
  echo "Building frontend assets..."
  npm install && npm run build
fi

echo "Starting Eolas at http://127.0.0.1:${PORT}/"
"$PHP" artisan serve --host=127.0.0.1 --port="$PORT"
