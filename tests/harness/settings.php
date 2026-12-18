<?php
/* Test harness: renders MatrixLogin.page the way Unraid does (Markdown first, then PHP),
 * with stand-ins for the few webGUI helpers it uses. Never installed on a server. */
require getenv('UM_TESTS') . '/.unraid/MarkdownExtra.inc.php';
if (!function_exists('_')) { function _($s) { return $s; } }
function mk_option($select, $value, $text, $extra = "") { return "<option value='$value'" . ($value == $select ? " selected" : "") . (strlen($extra) ? " $extra" : "") . ">$text</option>"; }
function parse_text($text) { return preg_replace_callback('/_\((.+?)\)_/m', function ($m) { return _($m[1]); }, $text); }
$root = getenv('UM_ROOT');
$page = file_get_contents("$root/usr/local/emhttp/plugins/unraid.matrix/MatrixLogin.page");
$page = substr($page, strpos($page, "\n---\n") + 5);
$page = str_replace('"/usr/local/emhttp/plugins/unraid.matrix/include/render.php"', "'$root/usr/local/emhttp/plugins/unraid.matrix/include/render.php'", $page);
?><!doctype html><html><head><meta charset="utf-8">
<script src="/webGui/javascript/dynamix.js"></script>
<script>var csrf_token = "TESTTOKEN"; function done(){ window.doneCalled = 1; } function swal(o){ window.lastSwal = o; }
// Copied from Unraid's DefaultPageLayout/HeadInlineJS.php: every jQuery POST gets the token appended as text.
$.ajaxPrefilter(function(s, orig, xhr){
  if (s.type.toLowerCase() == "post" && !s.crossDomain) {
    s.data = s.data || "";
    s.data += s.data?"&":"";
    s.data += "csrf_token="+csrf_token;
  }
});
</script>
<style>body{background:#1c1c1c;color:#ddd;font:13px sans-serif;padding:16px} dl{display:grid;grid-template-columns:220px 1fr;margin:6px 0} dt{font-weight:bold} dd{margin:0} blockquote{display:none} .green-text{color:#6c6}</style>
</head><body><iframe name="progressFrame" style="display:none"></iframe>
<?php eval('?>' . Markdown(parse_text($page))); ?>
<script>
// Copied from Unraid's DefaultPageLayout/BodyInlineJS.php: Apply starts locked and only unlocks
// when one of these kinds of field changes (colour pickers aren't in the list).
$(function(){
  $('input[value="Apply"]').prop('disabled',true);
  $('form').find('select,input[type=text],input[type=number],input[type=password],input[type=checkbox],input[type=radio],input[type=file],textarea').not('.lock').each(function(){$(this).on('input change',function() {
    var form = $(this).parentsUntil('form').parent();
    form.find('input[value="Apply"]').not('input.lock').prop('disabled',false);
  });});
});
</script>
</body></html>
