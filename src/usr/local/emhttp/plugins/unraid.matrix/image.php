<?php
/* Matrix Login: serves the stored logo / background to the settings page (webGUI login required). */
require_once __DIR__ . '/include/render.php';

$kind = $_GET['kind'] ?? '';
$file = isset(UM_IMAGES[$kind]) ? um_image_file($kind) : null;
if (!$file) { http_response_code(404); exit; }
header('Content-Type: ' . array_search(pathinfo($file, PATHINFO_EXTENSION), UM_IMAGE_TYPES, true));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
readfile($file);
