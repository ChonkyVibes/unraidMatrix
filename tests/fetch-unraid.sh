#!/bin/bash
# Downloads the few Unraid webGUI files the tests need (the stock login page and Unraid's
# Markdown parser for rendering the settings page) from github.com/unraid/webgui.
# Tracks Unraid's main branch, so CI also warns early if a new Unraid changes the login page.
set -euo pipefail
cd "$(dirname "$0")"
REF=${UNRAID_WEBGUI_REF:-master}
BASE=https://raw.githubusercontent.com/unraid/webgui/$REF/emhttp/plugins/dynamix/include
mkdir -p .unraid
for f in .login.php MarkdownExtra.inc.php MarkdownInterface.php Markdown.php MarkdownExtra.php; do
  curl -fsSL "$BASE/$f" -o ".unraid/$f"
done
curl -fsSL "https://raw.githubusercontent.com/unraid/webgui/$REF/emhttp/plugins/dynamix/javascript/dynamix.js" -o .unraid/dynamix.js  # includes jQuery
echo "Fetched Unraid webGUI files ($REF) into tests/.unraid/"
