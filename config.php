<?php
declare(strict_types=1);

const APP_VERSION = "0.8.0";
require_once __DIR__ . "/src/ENV.php";
require_once __DIR__ . "/src/Router.php";
require_once __DIR__ . "/src/Auth.php";

// http helper
function send_security_headers(): void {
  // ensure the xpb header get removed first 
  header_remove('X-Powered-By');
  header('X-Content-Type-Options: nosniff');
  header('X-Frame-Options: DENY');
  header('Referrer-Policy: no-referrer');
  header('Cross-Origin-Resource-Policy: cross-origin');
  header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
  header('X-Permitted-Cross-Domain-Policies: none');
  header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  if (request_is_https()) {
    header('Strict-Transport-Security: max-age=31536000');
  }
}

function apply_cors(): void {
  $allowed = env_list('CORS_ALLOWED_ORIGINS', ['*']);
  $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
  if (in_array('*', $allowed, true)) {
    header('Access-Control-Allow-Origin: *');
  } else {
    header('Vary: Origin');
    if ($origin !=='' & in_array($origin, $allowed ,true)) {
      header('Access-Control-Allow-Origin: ' . $origin);
    }
  }
  header('Access-Control-Allow-Methods: GET, HEAD, POST, DELETE, OPTIONS');
  header('Access-Control-Allow-Headers: Authorization, Content-Type, X-API-Key, Range, If-None-Match, If-Modified-Since, If-Range');
  header('Access-Control-Expose-Headers: Accept-Ranges, Content-Disposition, Content, Content-Length, Content-Range, ETag, Last-Modified, X-Media-Id');
  header('Access-Control-Max-Age: 86400');
}

function json_resp(array $payload, int $status = 200): never {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  if (!is_string($body)) {
    $body = '{"ok":false,"error":"Response encoding failed."}';
  }
  if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
    header('Content-Length: ' . strlen($body));
  } else {
    echo $body;
  }
  exit;
}

// for turning php ini's size like "8M" to bytes equivalents
function ini_bytes(string $val): int {
  $val = trim($val);
  if ($val === '' || preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $val, $m) !== 1) {
    return 0;
  }
  $multiplier = match (strtoupper($m[2] ?? '')) {
    'G' => 1024 * 1024 * 1024,
    'M' => 1024 * 1024,
    'K' => 1024,
    default => 1,
  };
  return (int) round((float) $m[1] * $multiplier);
}

// generate the id like supabase UUID
function gen_uuid(): string {
  $bytes = random_bytes(16);
  $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
  $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
  $hex = bin2hex($bytes);
  return sprintf(
    '%s-%s-%s-%s-%s',
    substr($hex, 0, 8),
    substr($hex, 8, 4),
    substr($hex, 12, 4),
    substr($hex, 16, 4),
    substr($hex, 20, 12)
  );
}

// for validating the hostname, ip, and the port
function sanitize_host(string $host): string {
  $host = trim($host);
  if ($host === '' || strlen($host) > 255 || preg_match('/[\x00-\x20\x7F]/', $host) === 1) {
    return '';
  }
  if ($host[0] === '[') {
    if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::(\d{1,5}))?$/', $host, $m) !== 1) {
      return '';
    }
    if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
      return '';
    }
    return $host;
  }
  if (preg_match('/^ ([A-Za-z0-9.-]+)(?::(\d{1,5}))?$/', $host, $m) !== 1) {
    return '';
  }
  if (($m[2] ?? '') !== '' && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
    return '';
  }
  $name = $m[1];
  if (strlen($name) > 253) {
    return '';
  }
  if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
    return $host;
  }
  foreach (explode('.', $name) as $label) {
    if ($label === '' || strlen($label) > 63 || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $label) !== 1) {
      return '';
    }
  }
  return $host;
}

function normalize_base_path(string $raw): string {
  $trimmed = trim(trim($raw), '/');
  if ($trimmed === '') {
    return '';
  }
  $segments = explode('/', $trimmed);
  foreach ($segments as $segment) {
    if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/^[A-Za-z0-9._~-]+$/', $segment) !== 1) {
      return '';
    }
  }
  return '/' . implode('/', $segments);
}

function normalize_public_base_url(string $raw): string {
  $url = trim($raw);
  if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20-\x7F\\\\]/', $url) === 1) {
    return '';
  }
  $parts = parse_url($url);
  if (!is_array($parts)) {
    return '';
  }
  $scheme = strtolower((string) ($parts['scheme'] ?? ''));
  if (($scheme !== 'http' && $scheme !== 'https') || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
    return '';
  }
  $host = (string) ($parts['host'] ?? '');
  $port = $parts['port'] ?? null;
  if ($host === '' || ($port !== null && ($port < 1 || $port > 65535))) {
    return '';
  }
  $authority = $host . ($port !== null ? ':' . $port : '');
  if (sanitize_host($authority) === '') {
    return '';
  }
  $path = (string) ($parts['path'] ?? '');
  if ($path !== '' && $path !== '/') {
    if ($path[0] !== '/') {
      return '';
    }
    $segments = explode('/', trim($path, '/'));
    foreach ($segments as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/^[A-Za-z0-9._~-]+$/', $segment) !== 1) {
        return '';
      }
    }
    $path = '/' . implode('/', $segments);
  } else {
    $path = '';
  }
  return $scheme . '://' . strtolower($authority) . $path;
}

function trusted_hosts(): array {
  $hosts = [];
  foreach (env_list('TRUSTED_HOSTS') as $entry) {
    $clean = sanitize_host($entry);
    if ($clean !== '') {
      $hosts[strtolower($clean)] = true;
    }
  }
  return array_keys($hosts);
}

function request_is_https(): bool {
  $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
  if (env_bool('TRUST_PROXY', false)) {
    $first = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
    if ($first === 'https') {
      return true;
    }
    if ($first === 'http') {
      return false;
    }
  }
  return $isHttps;
}

function request_base_url(): string {
  global $base_path;
  $configured = normalize_public_base_url((string) env('PUBLIC_BASE_URL', ''));
  if ($configured !== '') {
    return $configured;
  }
  $scheme = request_is_https() ? 'https' : 'http';
  $trusted = trusted_hosts();
  $requestHost = sanitize_host((string) ($_SERVER['HTTP_HOST'] ?? ''));
  if ($trusted !== []) {
    $lower = strtolower($requestHost);
    $host = ($lower !== '' && in_array($lower, $trusted, true)) ? $lower : $trusted[0];
    return $scheme . '://' . $host . $base_path;
  }
  $host = $requestHost;
  if ($host === '') {
    $name = trim((string) ($_SERVER['SERVER_NAME'] ?? ''));
    $candidate = (preg_match('/^[A-Za-z0-9.-]+$/', $name) === 1 || (str_starts_with($name, '[') && str_ends_with($name, ']'))) ? $name : '';
    if ($candidate !== '') {
      $port = (string) ($_SERVER['HTTP_HOST'] ?? '');
      if (ctype_digit($port) && (int) $port >=1 && (int) $port <= 65535) {
        $default = ($scheme === 'http' && (int) $port === 80) || ($scheme === 'https' && (int) $port === 443);
        if (!$default) {
          $candidate .= ":" . $port;
        }
      }
      $host = sanitize_host($candidate) ?: 'localhost';
    } else {
      $host = 'localhost';
    }
  }
  return $scheme . '://' . $host . $base_path;
}

// enabled when [STORAGE_DRIVER] values set to [mysql] but will require active database
function db(): mysqli {
  static $conn = null;
  if ($conn instanceof mysqli) {
    return $conn;
  }
  if (!class_exists(mysqli::class)) {
    throw new RuntimeException("PHP mysqli extension is required for using storage driver of mysql.");
  }
  mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
  try {
    $conn = new mysqli(
      (string) env('DB_HOST', '127.0.0.1'),
      (string) env('DB_USER', 'root'),
      (string) env('DB_PASS', ''),
      (string) env('DB_NAME', ''),
      env_int('DB_PORT', 3306)
    );
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone = '+00:00'");
    return $conn;
  } catch (\Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    throw new RuntimeException("Database connection unavailable. ", 0, $e);
  }
}
function db_query(string $sql, array $params = []): mysqli_result|bool {
  return $params === [] ? db()->query($sql) : db()->execute_query($sql, $params);
}

$configuredBase = trim((string) env('BASE_PATH', ''));
if ($configuredBase !== '') {
  $base_path = normalize_base_path($configuredBase);
} elseif (PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli') {
  $base_path = '';
} else {
  $base_path = normalize_base_path(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))));
}