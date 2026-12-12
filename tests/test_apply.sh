#!/bin/bash
# Apply / restore scenarios against a fake Unraid filesystem (no web server needed).
set -uo pipefail
TESTS=$(cd "$(dirname "$0")" && pwd)
REPO=$(dirname "$TESTS")
export UM_ROOT=${UM_ROOT:-$(mktemp -d)/fs}
bash "$TESTS/setup-root.sh"

I=$UM_ROOT/usr/local/emhttp/webGui/include
L=$I/.login.php
P=$UM_ROOT/usr/local/emhttp/plugins/unraid.matrix
CFG=$UM_ROOT/boot/config/plugins/unraid.matrix/unraid.matrix.cfg
STOCK=$TESTS/.unraid/.login.php
A="php $P/scripts/apply.php"
FAILS=0
ok() { if eval "$2"; then echo "PASS $1"; else echo "FAIL $1"; FAILS=$((FAILS+1)); fi; }
cfg() { printf '%s\n' "$@" > "$CFG"; }
# contains FILE NEEDLE: exact substring check (no regex, no shell-quoting games)
contains() { php -r 'exit(strpos(file_get_contents($argv[1]), $argv[2]) !== false ? 0 : 1);' "$1" "$2"; }
stock_logic() { php -r 'require $argv[1]; echo um_split(file_get_contents($argv[2]))[0];' "$P/include/render.php" "$1"; }
legacy_page() { sed 's/%%[A-Z0-9_]*%%/x/g' "$REPO/src/usr/local/emhttp/plugins/unraid.matrix/themes/${1}_login.php"; }  # a page themed by the old install.sh script

echo "--- fresh boot with defaults"
$A boot >/dev/null
ok "matrix theme applied"          "grep -q 'unraid.matrix theme=matrix' $L"
stock_logic "$STOCK" > "$UM_ROOT/stock-logic"
ok "keeps Unraid's login logic"    "contains $L \"\$(cat $UM_ROOT/stock-logic)\""
ok "theme HTML in place"           "grep -q 'const subtitleText' $L"
ok "no placeholders left"          "! grep -q '%%' $L"
ok "server name from Unraid"       "grep -q '<h1>Tower</h1>' $L"
ok "PHP lint"                      "php -l $L >/dev/null"
ok "fresh stock copy kept"         "cmp -s $STOCK $I/.login.unraid-matrix-stock.php"

echo "--- every theme applies"
for t in matrix space storm cyber amber synthwave minimal; do
  cfg "THEME=\"$t\""
  $A apply >/dev/null
  ok "$t applies + lints" "grep -q 'theme=$t ' $L && php -l $L >/dev/null && ! grep -q '%%' $L"
done

echo "--- nasty input is escaped"
cfg 'THEME="cyber"' 'SERVER_NAME="<?php system(1) ?> & <b>x</b>"' "SUBTITLE=\"it's </script><?= 1 ?>\"" \
    'BANNER="<script>alert(1)</script>"' 'ACCENT_COLOR="red;}body{"'
$A apply >/dev/null
php -r 'require $argv[1]; echo um_split(file_get_contents($argv[2]))[1];' "$P/include/render.php" "$L" > "$UM_ROOT/html"
H=$UM_ROOT/html
ok "no PHP tags from user text"    "! contains $H '<?php system' && ! contains $H '<?= 1'"
ok "name HTML-escaped"             "contains $H '&lt;?php system(1) ?&gt; &amp; &lt;b&gt;x&lt;/b&gt;'"
ok "subtitle JS-escaped"           "contains $H \"const subtitleText = 'it\\\\u0027s \\\\u003C\\\\/script\\\\u003E\""
ok "banner escaped"                "contains $H 'um-banner\">&lt;script&gt;alert(1)&lt;/script&gt;'"
ok "bad colour replaced"           "! grep -q 'red;}' $L"
ok "PHP lint"                      "php -l $L >/dev/null"

echo "--- extras"
cfg 'THEME="minimal"' 'BANNER="Authorised access only"' 'MOTION="reduced"'
php -r "require '$P/include/render.php'; um_store_image('logo', '$TESTS/fixtures/logo.png', filesize('$TESTS/fixtures/logo.png'));"
$A apply >/dev/null
ok "banner shown"                  "grep -q 'um-banner\">Authorised access only' $L"
ok "motion setting in page"        "grep -q \"var mode = 'reduced'\" $L"
ok "logo embedded"                 "grep -q 'class=\"um-logo\" src=\"data:image/png;base64,' $L"
ok "non-image upload refused"      "php -r \"require '$P/include/render.php'; exit(um_store_image('logo', '$REPO/README.md', 10) ? 0 : 1);\""
php -r "require '$P/include/render.php'; um_remove_image('logo');"

echo "--- random modes"
cfg 'THEME="random-boot"'
$A apply >/dev/null
ok "random-boot picks a theme"     "grep -Eq 'theme=random-boot:(matrix|space|storm|cyber|amber|synthwave|minimal) ' $L && php -l $L >/dev/null"
cfg 'THEME="random-load"'
$A apply >/dev/null
ok "random-load page"              "grep -q 'theme=random-load ' $L && grep -q 'array_rand' $L && php -l $L >/dev/null"
ok "random-load renders all 7"     "[ \$(ls $P/rendered/*.php | wc -l) -eq 7 ]"
ok "renders lint"                  "for f in $P/rendered/*.php; do php -l \$f >/dev/null || exit 1; done"
ok "renders use own colours"       "grep -q '#ffb000' $P/rendered/amber.php && grep -q '#00ff41' $P/rendered/matrix.php"

echo "--- re-apply while themed (plugin update)"
cfg 'THEME="space"'
$A apply >/dev/null
ok "space applied from stock copy" "grep -q 'theme=space ' $L && [ \$(grep -c 'unraid.matrix theme' $L) -eq 1 ]"

echo "--- turn off"
cfg 'ENABLED="no"'
$A apply >/dev/null
ok "stock restored byte-for-byte"  "cmp -s $STOCK $L"

echo "--- page themed by the old install.sh"
rm -f "$I/.login.unraid-matrix-stock.php"
cp "$STOCK" "$I/.login_backup.php"
legacy_page storm > "$L"
cfg 'THEME="storm"'
$A apply >/dev/null
ok "takes over cleanly"            "grep -q 'theme=storm ' $L && cmp -s $STOCK $I/.login.unraid-matrix-stock.php"
$A restore >/dev/null
ok "restore -> stock"              "cmp -s $STOCK $L"

echo "--- safety: nothing to restore from"
rm -f "$I/.login_backup.php" "$I/.login.unraid-matrix-stock.php"
legacy_page storm > "$L"; cp "$L" "$UM_ROOT/before"
$A apply >/dev/null
ok "login page left alone"         "cmp -s $UM_ROOT/before $L"

echo "--- safety: unexpected stock layout"
echo '<html>new login</html>' > "$L"
$A apply >/dev/null
ok "login page left alone"         "grep -qx '<html>new login</html>' $L"
ok "error remembered for the page" "grep -q '^error|' $UM_ROOT/tmp/unraid.matrix.last"

echo
[ $FAILS -eq 0 ] && echo "test_apply: all passed" || echo "test_apply: $FAILS failed"
exit $FAILS
