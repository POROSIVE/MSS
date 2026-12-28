<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
require_once __DIR__ . "/config.php";
// api routes
if ($match && $match['type'] === 'api') {
  header('Content-Type: application/json; charset=utf-8');
  $params = $match['params'];
  $handlers = require $match['file'];
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  if (is_array($handlers) && isset($handlers[$method]) && is_callable($handlers[$method])) {
    $response = $handlers[$method]($params);
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
  }
  http_response_code(405);
  echo json_encode(['error' => 'Method forbidden']);
  exit;
}
// auto verif csrf on state changing reqs
csrf_verify();
// metadata
$meta = [
   'title' => 'MST',
   'body_class' => '',
   'status' => 200 
  ];
$params = $match['params'] ?? [];
$viewFile = $match['file'] ?? (__DIR__ . '/apps/404.php');
if ($match === null) {
  $meta['title'] = 'page not found';
  $meta['status'] = 404;
}
// global image path helper
function public_sls(string $path): string {
  global $base_path;
  $clean = ltrim($path, '/');
  if (str_contains($clean, '..') || !preg_match('/\.(png|jpe?g|gif|webp|avif|svg|ico)$/i', $clean)) {
    return '';
  }
  return htmlspecialchars($base_path . '/public/' . $clean, ENT_QUOTES, 'UTF-8');
}
// basically the same except for script
function script_sls(string $path): string {
  global $base_path;
  $clean = ltrim($path, '/');
  if (str_contains($clean, '..') || !preg_match('/\.(m?js)$/i', $clean)) {
    return '';
  }
  return htmlspecialchars($base_path . '/script/' . $clean, ENT_QUOTES, 'UTF-8');
}
// execute page first inside the output buffer so it can set $meta['title'] or redirect
ob_start();
if (is_file($viewFile)) {
  (static function (string $__file, array &$meta, array $params, string $base_path): void {
    require $__file;
  })($viewFile, $meta, $params, $base_path);
} else {
  echo '<center><h1>404 - Page not found</h1></center>';
}
$children = ob_get_clean();
http_response_code($meta['status']);
// wrap the inner nested layouts
foreach (array_reverse($match['layouts'] ?? []) as $layoutFile) {
  ob_start();
  (static function (string $__layout, string $children, array &$meta, string $base_path): void {
    require $__layout;
  })($layoutFile, $children, $meta, $base_path);
  $children = ob_get_clean();
}
?>