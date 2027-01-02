<?php
declare(strict_types=1);

final class Auth {
  public const MIN_SECRET = 32;
  public const MAX_SECRET = 4096;
  public static function isPlaceholder(string $secret): bool {
    $value = strtolower(trim($secret));
    return $value === '' || preg_match('/^(?:replace[_-]?with|change[_-]?me|your[_-]?|placeholder|example[_-]?key)/', $value) === 1;
  }

  public static function isUsable(string $secret): bool {
    $secret = trim($secret);
    $length = strlen($secret);
    if ($length < self::MIN_SECRET || $length > self:: MAX_SECRET) {
      return false;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $secret) === 1 || self::isPlaceholder($secret)) {
      return false;
    }
    return preg_match('/^(.)\1+$/s', $secret) !== 1;
  }

  private static function envKeys(string $name): array {
    return array_values(array_filter(env_list($name), [self::class, 'isUsable']));
  }

  private static function credentials(): array {
    $headerKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (($headerKey === '' || $authHeader === '') && function_exists('getallheaders')) {
      foreach (getallheaders() ?: [] as $name => $value) {
        $lower = strtolower((string) $name);
        if ($lower === 'x-api-key' && $headerKey === '' && trim((string) $value) !== '') {
          $headerKey = trim((string) $value);
        } elseif ($lower === 'authorization' && $authHeader === '') {
          $authHeader = (string) $value;
        }
      }
    }
    if ($headerKey !== '') {
      return ['key' => $headerKey, 'via' => 'header'];
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m) && trim($m[1]) !== '') {
      return ['key' => trim($m[1]), 'via' => 'header'];
    }
    if (env_bool('ALLOW_QUERY_KEY', false) && isset($_GET['api_key']) && is_string($_GET['api_key'])) {
      $queryKey = trim($_GET['api_key']);
      if ($queryKey !== '') {
        return ['key' => $queryKey, 'via' => 'query'];
      }
    }
    return ['key' => '', 'via' => ''];
  }

  public static function authenticate(): ?array {
    $credentials = self::credentials();
    $provided = $credentials['key'];
    // it's a no to weak and placeholder creds
    if (!self::isUsable($provided)) {
      return null;
    }
    foreach (self::envKeys('WEBSITE_API_KEYS') as $i => $secret) {
      if (hash_equals($secret, $provided)) {
        return ['client_type' => 'website', 'scope' => 'write', 'label' => 'website_'.($i + 1), 'via' => $credentials['via']];
      }
    }
    foreach (self::envKeys('DESKTOP_API_KEYS') as $i => $secret) {
      if (hash_equals($secret, $provided)) {
        return ['client_type' => 'desktop', 'scope' => 'read', 'label' => 'desktop_'.($i + 1), 'via' => $credentials['via']];
      }
    }

    if (Media::driver() === 'mysql') {
      $hash = hash('sha256', $provided);
      $row = db_query('SELECT id, label, client_type, scope, key_hash FROM api_keys WHERE key_hash = ? AND is_active = 1 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) LIMIT 1', [$hash])->fetch_assoc();
      if ($row && hash_equals((string) $row['key_hash'], $hash)) {
        db_query('UPDATE api_keys SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        $type = (string) $row['client'] === 'desktop' ? 'desktop' : 'website';
        $scope = ($type === 'website' && (string) $row['scope'] === 'write') ? 'write' : 'read';
        $label = substr(preg_replace('/[\x00-\x1F\x7F]/', '', (string) $row['label']) ?? '', 0, 100);
        return [
          'client_type' => $type,
          'scope'       => $scope,
          'label'       => $label !== '' ? $label : $type,
          'via'         => $credentials['via'],
        ];
      }
    }
    return null;
  }
  
  public static function requireScope(string $required): array {
    $identity = self::authenticate();
    if ($identity === null) {
      header('WWW-Authenticate: Bearer realm="MSS"');
      json_resp(['ok' => false, 'error' => 'Invalid API key.'], 401);
    }
    if ($required === 'write' && $identity['via'] === 'query') {
      json_resp(['ok' => false, 'error' => 'Write header key required.'], 403);
    }
    if ($required === 'write' && $identity['scope'] !== 'write') {
      json_resp(['ok' => false, 'error' => 'Forbidden request for read-only clients.'], 403);
    }
    return $identity;
  }

  // for health check
  public static function status(): array {
    $raw = array_merge(env_list('WEBSITE_API_KEYS'), env_list('DESKTOP_API_KEYS'));
    $placeholders = 0;
    $weak = 0;
    foreach ($raw as $secret) {
      if (self::isPlaceholder($secret)) {
        $placeholders++;
      } elseif (self::isUsable($secret)) {
        $weak++;
      }
    }
    return [
      'placeholder_keys_ignored'  => $placeholders,
      'weak_keys_ignored' => $weak,
      'query_keys_enabled'=> env_bool('ALLOW_QUERY_KEY', false),
      'website_keys'      => count(self::envKeys('WEBSITE_API_KEYS')),
      'desktop_keys'      => count(self::envKeys('DESKTOP_API_KEYS')),
    ];
  }
}