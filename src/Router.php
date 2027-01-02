<?php
declare(strict_types=1);

// the same like it was before in /index.php with modification for route.php only and stripped from custom layout
// Resolves URL segments inside /apps supporting static folders and [param] folders.
// Strictly validates segment characters and realpath boundaries to prevent LFI.
function resolve_app_route(string $appsRoot, array $segments): ?array {
  $realRoot = realpath($appsRoot);
  if ($realRoot === false) {
    return null;
  }
  $dir = $realRoot;
  $params = [];
  foreach ($segments as $segment) {
    $segment = rawurldecode($segment);
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $segment)) {
      return null;
    }
    $static = $dir . DIRECTORY_SEPARATOR . $segment;
    if ($static !== false && is_dir($static) && str_starts_with($static, $realRoot . DIRECTORY_SEPARATOR)) {
      $dir = $static;
      continue;
    }
    $dynamic = null;
    foreach (scandir($dir) ?: [] as $entry) {
      if (!preg_match('/^\[([a-zA-Z0-9_]+)\]$/', $entry, $m)) {
        continue;
      }
      $candidate = realpath($dir . DIRECTORY_SEPARATOR . $entry);
      if ($candidate !== false && is_dir($candidate) && str_starts_with($candidate, $realRoot . DIRECTORY_SEPARATOR)) {
        $dynamic = $candidate;
        $params[$m[1]] = $segment;
        break;
      }
    }
    if ($dynamic === null) {
      return null;
    }
    $dir = $dynamic;
  }
  $route = $dir . DIRECTORY_SEPARATOR . 'route.php';
  return is_file($route) ? ['file' => $route, 'params' => $params] : null;
}