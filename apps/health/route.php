<?php
declare(strict_types=1);
return [
  // return 200 if health, 503 on a troubles
  'GET' => static function (): array {
    $checks = [];
    $warnings = [];
    $checks[] = ['name' => 'php', 'ok' => PHP_VERSION_ID >= 80200, 'detail' => 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' (requires ver >= 8.2)'];
    $checks[] = ['name' => 'fileinfo', 'ok' => extension_loaded('fileinfo'), 'detail' => extension_loaded('fileinfo') ? 'loaded' : 'missing'];
    $driverOk = true;
    try {
      $driver = Media::driver();
    } catch (Throwable) {
      $driver = 'invalid';
      $driverOk = false;
    }
    $checks[] = ['name' => 'storage_driver', 'ok' => $driverOk, 'detail' => $driverOk ? $driver : 'unsupported STORAGE_DRIVER'];
    foreach (['storage_uploads' => 'uploadsDir', 'storage_metadata' => 'metaDir'] as $name => $method) {
      $ok = false;
      try {
        $dir = Media::$method();
        $ok = is_dir($dir) && is_writable($dir);
      } catch (Throwable) {
      }
      $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $ok ? 'writable' : 'not writable'];
    }
    if ($driverOk && $driver === 'mysql') {
      $dbOk = false;
      try {
        db_query('SELECT 1 FROM media_files LIMIT 0');
        db_query('SELECT 1 FROM api_keys LIMIT 0');
        $dbOk = true;
      } catch (Throwable) {
      }
      $checks[] = ['name' => 'database', 'ok' => $dbOk, 'detail' => $dbOk ? 'connected' : 'database or required table is not available'];
    }
    $configuredMax = env_int('MAX_UPLOAD_BYTES', 26214400);
    if ($configuredMax <= 0) {
      $warnings[] = 'MAX_UPLOAD_BYTES is not configured, currently using value(26214400)';
    }
    $max = Media::maxUpload();
    $iniUpload = ini_bytes((string) ini_get('upload_max_filesize'));
    $iniPost = ini_bytes((string) ini_get('post_max_size'));
    if ($iniUpload > 0 && $iniUpload < $max) {
      $warnings[] = "PHP upload_max_filesize({$iniUpload}) is lower than the MAX_UPLOAD_BYTES({$max})";
    }
    if ($iniPost > 0 && $iniPost < $max) {
      $warnings[] = "PHP post_max_size({$iniPost}) is lower than the MAX_UPLOAD_BYTES({$max})";
    }
    $checks[] = ['name' => 'upload_limit', 'ok' => true, 'detail' => "MAX_UPLOAD_BYTES={$max}; upload_max_filesize=".((string) ini_get('upload_max_filesize') ?: 'unknown')."; post_max_size=".((string) ini_get('post_max_size') ?: 'unknown').";"];
    $rawBase = trim((string) env('BASE_PATH', ''));
    if ($rawBase !== '' && $rawBase !== '/' && normalize_base_path($rawBase) === '') {
      $warnings[] = 'Invalid BASE_PATH value and is ignored by server.';
    }
    $rawPublic = trim((string) env('PUBLIC_BASE_URL', ''));
    $trusted = trusted_hosts();
    if ($rawPublic === '') {
      if ($trusted === []) {
        $warnings[] = 'PUBLIC_BASE_URL value is not set; generated URLs uses the request host header, please set the value of PUBLIC_BASE_URL or TRUSTED_HOSTS.';
      }
    } elseif (normalize_public_base_url($rawPublic) === '') {
      $warnings[] = 'Invalid PUBLIC_BASE_URL value and is ignored by server.';
    }
    $rawTrusted = env_list('TRUSTED_HOSTS');
    $badTrusted = count(array_filter($rawTrusted, static fn(string $entry): bool => sanitize_host($entry) === ''));
    if ($badTrusted > 0) {
      $warnings[] = $badTrusted . ' TRUSTED_HOSTS entr' . ($badTrusted === 1 ? 'y is' : 'ies are') . ' invalid and ignored';
    }
    if (in_array('*', env_list('CORS_ALLOWED_ORIGINS', ['*']), true)) {
      $warnings[] = "CORS_ALLOWED_ORIGINS is set to '*', do not use this value in production.";
    }
    if (Media::allowedMimes() === []) {
      $warnings[] = 'ALLOWED_MIMES have no supported media and all upload will be rejected.';
    }
    $envFile= dirname(__DIR__, 2) . '/.env';
    if (is_file($envFile) && (($perms = @fileperms($envFile)) !== false) && ($perms & 0o007) !== 0) {
      $warnings[] = 'ALLOWED_MIMES have no supported media and all upload will be rejected.';
    }

    $auth = Auth::status();
    if ($auth['placeholder_keys_ignored'] > 0) {
      $warnings[] = $auth['placeholder_keys_ignored'] . ' Placeholder keys ignored.';
    }
    if ($auth['weak_keys_ignored'] > 0) {
      $warnings[] = $auth['weak_keys_ignored'] . ' API keys ignored, use atleast 32 random chars.';
    }
    if ($driverOk && $driver === 'filesystem') {
      if ($auth['website_keys'] === 0) {
        $warnings[] = 'No usable WEBSITE_API_KEYS configured, upload & delete disabled';
      }
      if ($auth['desktop_keys'] === 0) {
        $warnings[] = 'No usable DESKTOP_API_KEYS configured, read access for desktop api is disabled';
      }
    }
    if ($auth['query_keys_enabled']) {
      $warnings[] = 'ALLOW_QUERY_KEYS is enabled, query string keys are read-only and can leak through logs. Header is preferred.';
    }
    $ok = !in_array(false, array_column($checks, 'ok'), true);
    return [
      '_status'   => $ok ? 200 : 503,
      'ok'        => $ok,
      'status'    => $ok ? 'ok' : 'degraded',
      'service'   => 'MSS',
      'version'   => APP_VERSION,
      'time'      => gmdate('c'),
      'driver'    => $driverOk ? $driver : 'invalid',
      'checks'    => $checks,
      'warnings'  => $warnings,
    ];
  },
];