<?php
declare(strict_types=1);

// the .env loader
function parse_env(string $contents): array {
  $values = [];
  $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
  foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || $line[0] === ';') {
      continue;
    }
    if (str_starts_with($line, 'export ')) {
      $line = trim(substr($line, 7));
    }
    $eq = strpos($line, '=');
    if ($eq === false) {
      continue;
    }
    $key = trim(substr($line, 0, $eq));
    if ($key == '') {
      continue;
    }

    $rawValue = trim(substr($line, $eq + 1));
    $parsed = null;
    if ($rawValue !== '' && ($rawValue[0] === '"' || $rawValue[0] === "'")) {
      $quote = $rawValue[0];
      $end = null;
      for ($i=1, $len = strlen($rawValue); $i < $len; $i++) {
        if ($quote === '"' && $rawValue[$i] === '\\') {
          $i++;
          continue;
        }
        if ($rawValue[$i] === $quote) {
          $end = $i;
          break;
        }
      }
      if ($end !== null) {
        $after = trim(substr($rawValue, $end + 1));
        if ($after === '' || $after[0] === '#') {
          $parsed = substr($rawValue, 1, $end - 1);
          if ($quote === '"') {
            $parsed = preg_replace_callback(
              '/\\\\(["\\\\nrt])/',
              static fn(array $m): string => match ($m[1]) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                '"' => '"',
                default => '\\',
              },
              $parsed
            ) ?? $parsed;
          }
        }
      }
    }
    if ($parsed === null) {
      # for the unquoted values
      $parsed = rtrim(preg_replace('/\s+#.*$/', '', $rawValue) ?? $rawValue);
    }
    $values[$key] = $parsed;
  }
  return $values;
}

function env_file(): array {
  static $values = null;
  if (is_array($values)) {
    return $values;
  }
  $path = __DIR__ . '/.env';
  $raw = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
  $values = is_string($raw) ? parse_env($raw) : [];
  return $values;
}

function env(string $key, mixed $default = null): mixed {
  $system = getenv($key);
  if ($system !== false) {
    return $system;
  }
  $file = env_file();
  return array_key_exists($key, $file) ? $file[$key] : $default;
}

function env_bool(string $key, bool $default = false): bool {
  $src = env($key, null);
  if ($src === null) {
    return $default;
  }
  if (is_bool($src)) {
    return $src;
  }
  $val = strtolower(trim((string) $src));
  if (in_array($val, ["1", "true", "yes", "on"], true)) {
    return true;
  }
  if (in_array($val, ["0", "false", "no", "off", ""], true)) {
    return false;
  }
  return $default;
}

function env_int(string $key, int $default = 0): int {
  $src = env($key, null);
  return ($src === null || trim((string) $src) === '') ? $default : (int) $src;
}

function env_list(string $key, array $default = []): array {
  $src = env($key, null);
  if ($src === null || trim((string) $src) === '') {
    return $default;
  }
  $items = array_map('trim', explode(',', (string) $src));
  return array_values(array_filter($items, static fn(string $value): bool => $value !== ''));
}