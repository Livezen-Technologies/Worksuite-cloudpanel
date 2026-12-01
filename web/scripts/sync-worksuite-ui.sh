#!/usr/bin/env bash
# Vendor WorkSuite UI's standalone bundle (shared header, app launcher, sidebar, OneAuth client) into public/worksuite-ui/.
#
# WorkSuite UI is not on a package registry yet. This uses a Worksuite-UI checkout next to this repository
# (WORKSUITE_UI_DIR, default ../../Worksuite-UI), cloning it if missing, optionally at WORKSUITE_UI_REF,
# builds the adapter when its assets are absent, then copies the two files and records the commit.
#
#   web/scripts/sync-worksuite-ui.sh                 # use the checkout as it is
#   WORKSUITE_UI_REF=main web/scripts/sync-worksuite-ui.sh
set -euo pipefail
cd "$(dirname "$0")/.."

UI_DIR="${WORKSUITE_UI_DIR:-../../Worksuite-UI}"
if [ ! -d "$UI_DIR/adapters/codeigniter4" ]; then
  git clone "${WORKSUITE_UI_REPO:-https://github.com/Livezen-Technologies/Worksuite-UI.git}" "$UI_DIR"
fi
if [ -n "${WORKSUITE_UI_REF:-}" ]; then
  git -C "$UI_DIR" fetch --quiet origin "$WORKSUITE_UI_REF"
  git -C "$UI_DIR" checkout --quiet FETCH_HEAD
  rm -f "$UI_DIR/adapters/codeigniter4/assets/worksuite-ui.iife.js"
fi
ASSETS="$UI_DIR/adapters/codeigniter4/assets"
if [ ! -f "$ASSETS/worksuite-ui.iife.js" ]; then
  (cd "$UI_DIR" && pnpm install --frozen-lockfile && pnpm -r --filter "@worksuite/codeigniter4..." build)
fi

mkdir -p public/worksuite-ui
cp "$ASSETS/worksuite-ui.iife.js" "$ASSETS/worksuite-ui.css" public/worksuite-ui/
git -C "$UI_DIR" rev-parse --short HEAD > public/worksuite-ui/WORKSUITE_UI_VERSION
echo "WorkSuite UI $(cat public/worksuite-ui/WORKSUITE_UI_VERSION) copied to web/public/worksuite-ui/"
