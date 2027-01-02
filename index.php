<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
require_once __DIR__ . "/config.php";
send_security_headers();
apply_cors();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
  http_response_code(204);
  exit;
}
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($requestPath) || $requestPath === '') {
  $requestPath = '/';
}
if ($base_path !== '' && ($requestPath === $base_path || str_starts_with($requestPath, $base_path . '/'))) {
  $requestPath = substr($requestPath, strlen($base_path));
}

$segments = array_values(array_filter(explode('/', trim($requestPath, '/')), 'strlen'));
try {
  $match = resolve_app_route(__DIR__ . '/apps', $segments);
  if ($match === null) {
    json_resp(['ok' => false, 'error' => 'Endpoint not found'], 404);
  }
  $handlers = require $match['file'];
  if (!is_array($handlers) || !isset($handlers[$method]) || !is_callable($handlers[$method])) {
    if (is_array($handlers) && $handlers !== []) {
      header('Allow: ' . implode(', ', array_map('strval', array_keys($handlers))) . ', OPTIONS');
    }
    json_resp(['ok' => false, 'error' => 'Method not allowed'], 405);
  }
  $result = $handlers[$method]($match['params']);
  if (is_array($result)) {
    $status = isset($result['_status']) && is_int($result['_status']) ? $result['_status'] : 200;
    unset($result['_status']);
    json_resp($result, $status);
  }
} catch (Throwable $e) {
  error_log('Unhandled internal error: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
  if (!headers_sent()) {
    json_resp(['ok' => false, 'error' => 'Internal server error'], 500);
  }
  exit;
}