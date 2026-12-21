#!/usr/bin/env bash
#
# Build a distributable zip that is guaranteed not to contain local secrets,
# logs, session state or editor noise.
#
# Usage:  bin/package.sh [output.zip]
#
# The archive includes vendor/ so the recipient can run it without Composer.
# It always includes .env.example and never .env / .env.local / *.local.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STAMP="$(date +%Y%m%d-%H%M)"
OUT="${1:-$ROOT/dist/wa-woocommerce-v13-$STAMP.zip}"

mkdir -p "$(dirname "$OUT")"

# Refuse to package a tree whose .env is world-readable for no reason? No:
# .env presence is normal. The archive simply must exclude it.

cd "$ROOT"

zip -r -q "$OUT" . \
  -x '.env' \
  -x '.env.bak*' \
  -x '.env.local' \
  -x '.env.*.local' \
  -x '.git/*' \
  -x '.DS_Store' \
  -x '*/__MACOSX/*' \
  -x 'dist/*' \
  -x 'var/*' \
  -x 'tmp/*' \
  -x 'tests/tmp/*' \
  -x '*.log' \
  -x '*.bak' \
  -x '*.zip' \
  -x '*.sqlite' \
  -x '*.sqlite3' \
  -x 'vendor/bin/*' \
  -x 'composer.phar'

# Hard gate: the archive must not contain an .env file anywhere.
LISTING="$(unzip -Z1 "$OUT")"
if printf '%s\n' "$LISTING" | grep -Eq '(^|/)\.env$|(^|/)\.env\.(local|production|development|staging)$'; then
  echo "REFUSING: archive contains an .env file" >&2
  rm -f "$OUT"
  exit 1
fi

# Hard gate: no obvious live credentials in tracked project files.
if unzip -p "$OUT" \
  | grep -aE '(ck_[A-Za-z0-9]{20,}|cs_[A-Za-z0-9]{20,}|sk-[A-Za-z0-9]{20,}|EAA[A-Za-z0-9]{20,}|AIza[A-Za-z0-9_-]{20,})' \
  >/dev/null; then
  echo "REFUSING: archive appears to contain a credential" >&2
  rm -f "$OUT"
  exit 1
fi

echo "Wrote $OUT"
unzip -Z1 "$OUT" | wc -l | awk '{print "files:", $1}'
ls -lh "$OUT" | awk '{print "size:", $5}'
