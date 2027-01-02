<?php
declare(strict_types=1);

final class Media {
  private const MIMES = [
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'image/webp'      => 'webp',
    'image/gif'       => 'gif',
    'image/avif'      => 'avif',
    'video/mp4'       => 'mp4',
    'video/webm'      => 'webm',
    'audio/mpeg'      => 'mp3',
    'audio/ogg'       => 'ogg',
    'audio/wav'       => 'wav',
    'audio/flac'      => 'flac',
    'application/pdf' => 'pdf',
  ];
  private const ALIASES = [
    'image/jpg'         => 'image/jpeg',
    'image/pjpg'        => 'image/jpeg',
    'audio/x-wav'       => 'audio/wav',
    'audio/wave'        => 'audio/wav',
    'audio/vnd.wave'    => 'audio/wav',
    'audio/x-flac'      => 'audio/flac',
    'audio/mp3'         => 'audio/mpeg',
    'audio/x-mpeg'      => 'audio/mpeg',
    'application/x-pdf' => 'application/pdf',
  ];
  private const ID_PATTERN = '[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}';
  public static function driver(): string {
    $driver = strtolower(trim((string) env('STORAGE_DRIVER', 'filesystem')));
    if ($driver === '') {
      $driver = 'filesystem';
    }
    if ($driver !== 'filesystem' && $driver !== 'mysql') {
      throw new Exception("STORAGE_DRIVER can only be set between 'filesystem' or 'mysql'.");
    }
    return $driver;
  }

  private static function storageRoot(): string {
    $configured = trim((string) env('STORAGE_PATH', ''));
    if ($configured === '') {
      return dirname(__DIR__) . '/storage';
    }
    $path = str_replace('\\', '/', $configured);
    $absolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1;
    return rtrim($absolute ? $path : dirname(__DIR__) . '/' . ltrim($path, '/'), '/');
  }

  private static function ensureDir(string $dir): string {
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
      throw new Exception("Unable to create storage directory.");
    }
    return $dir;
  }

  public static function uploadsDir(): string {
    return self::ensureDir(self::storageRoot() . '/uploads');
  }

  public static function metaDir(): string {
    return self::ensureDir(self::storageRoot() . '/meta');
  }

  public static function maxUpload(): int {
    $configured = env_int('MAX_UPLOAD_BYTES', 26214400);
    return $configured > 0 ? $configured : 26214400;
  }

  public static function normalizeMime(string $mime): string {
    $mime = strtolower(trim(explode(';', $mime)[0] ?? ''));
    return self::ALIASES[$mime] ?? $mime;
  }

  public static function allowedMimes(): array {
    $allowed = [];
    foreach (env_list('ALLOWED_MIMES', array_keys(self::MIMES)) as $mime) {
      $normalized = self::normalizeMime($mime);
      if (isset(self::MIMES[$normalized])) {
        $allowed[$normalized] = true;
      }
    }
    return array_keys($allowed);
  }

  public static function isValidId(string $id): bool {
    return preg_match('/^' . self::ID_PATTERN . '$/i', trim($id)) === 1;
  }

  public static function normalizeId(string $raw): string {
    if (preg_match('/^(' . self::ID_PATTERN . ')(?:\.[a-z0-9]{1,8})?$/i', trim($raw), $m) === 1) {
      return strtolower($m[1]);
    }
    return '';
  }

  public static function validateNamespace(string $raw): array {
    $clean = trim($raw);
    if ($clean === '') {
      return ['ok' => false, 'value' => 'default'];
    }
    if (strlen($clean) > 64 || preg_match('/^[A-Za-z0-9_-]+$/', $clean) !== 1) {
      return ['ok' => false, 'value' => 'Invalid namespace.'];
    }
    return ['ok' => true, 'value' => $clean];
  }

  public static function validateVisibility(string $raw): array {
    $value = strtolower(trim($raw));
    if ($value === '') {
      $value = env_bool('PUBLIC_READ_DEFAULT', true) ? 'public' : 'private';
    }
    if ($value !== 'public' && $value !== 'private') {
      return ['ok' => false, 'value' => 'Invalid visibility.'];
    }
    return ['ok' => true, 'value' => $value];
  }

  public static function formatRecord(array $record): array {
    $base = request_base_url();
    $id = (string) $record['id'];
    return [
      'id'            => $id,
      'namespace'     => (string) $record['namespace'],
      'original_name' => (string) $record['original_name'],
      'mime_type'     => (string) $record['mime_type'],
      'extension'     => (string) $record['extension'],
      'size_bytes'    => (int) $record['size_bytes'],
      'sha256'        => (string) $record['sha256'],
      'visibility'    => (string) $record['visibility'],
      'uploaded_by'   => (string) $record['uploaded_by'],
      'created_at'    => (string) $record['created_at'],
      'url'           => $base . '/api/media/' . $id,
      'info_url'      => $base . '/api/media/' . $id . '/info',
    ];
  }

  private static function truncateUTF8(string $value, int $maxBytes): string {
    if (strlen($value) <= $maxBytes) {
      return $value;
    }
    if (preg_match('//u', $value) !== 1) {
      return substr($value, 0, $maxBytes);
    }
    $out = '';
    foreach (preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
      if (strlen($out) + strlen($char) > $maxBytes) {
        break;
      }
      $out .= $char;
    }
    return $out;
  }

  private static function normalizeName(string $raw, string $fallback): string {
    $name = basename(str_replace('\\', '/', $raw));
    if (preg_match('//u', $name) !== 1) {
      $name = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? '';
    }
    $name = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $name) ?? '';
    $name = preg_replace('/[^\p{L}\p{N}\p{M}._ -]+/u', '_', $name) ?? '';
    if ($name === '' || $name === '.' || $name === '..') {
      $name = $fallback;
    }
    $name = rtrim(self::truncateUTF8($name, 255), " .\\t");
    return $name !== '' ? $name : $fallback;
  }

  public static function upload(array $file, string $namespace = 'default', string $visibility = '', string $uploadedBy = 'website'): array {
    $fail = static fn(int $status, string $error): array => ['ok' => false, 'status' => $status, 'error' => $error];
    if (isset($file['error']) && is_array($file['error'])) {
      return $fail(400, 'only one file each request is supported, upload one file in a "file" field');
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
      $status = in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400;
      $message = match ($err) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds server size limit.',
        UPLOAD_ERR_PARTIAL  => 'Uploaded file was only partially uploaded.',
        UPLOAD_ERR_NO_FILE  => 'No file provided from "file" field.',
        default  => 'File upload failed.',
      };
      return $fail($status, $message);
    }

    $tmp = $file['tmp_name'] ?? '';
    if (!is_string($tmp) || $tmp === '' || !is_uploaded_file($tmp)) {
      return $fail(400, 'Invalid payload.');
    }
    $size = @filesize($tmp);
    if ($size === false) {
      return $fail(400, 'Unable to determine file size.');
    }
    if ($size <= 0) {
      return $fail(400, 'Empty uploaded file.');
    }
    $max = self::maxUpload();
    if ($size > $max) {
      return $fail(413, 'File exceeds maximum allowed size('. $max .').');
    }
    if (!class_exists(finfo::class)) {
      return $fail(500, 'Server missing PHP fileinfo extension.');
    }

    $rawMime = strtolower(trim((string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp)));
    $mime = self::normalizeMime($rawMime);
    if (!in_array($mime, self::allowedMimes(), true) || !isset(self::MIMES[$mime])) {
      return $fail(415, 'Unsupported media type: '. ($rawMime !== '' ? substr($rawMime, 0, 120) : 'unknown'));
    }
    $ns = self::validateNamespace($namespace);
    if (!$ns['ok']) {
      return $fail(422, $ns['error']);
    }
    $vis = self::validateVisibility($visibility);
    if (!$vis['ok']) {
      return $fail(422, $vis['error']);
    }

    $extension = self::MIMES[$mime];
    $id = gen_uuid();
    $storedName  = $id .'.'. $extension;
    $target = self::uploadsDir() . DIRECTORY_SEPARATOR . $storedName;
    $originalName = self::normalizeName(is_string($file['name'] ?? null) ? $file['name'] : '', $storedName);
    $sha256 = hash_file('sha256', $tmp) ?: '';
    $record = [
      'id'            => $id,
      'namespace'     => (string) $ns['value'],
      'original_name' => $originalName,
      'stored_name'   => $storedName,
      'mime_type'     => $mime,
      'extension'     => $extension,
      'size_bytes'    => $size,
      'sha256'        => $sha256,
      'visibility'    => (string) $vis['value'],
      'uploaded_by'   => self::truncateUTF8($uploadedBy, 64),
      'created_at'    => gmdate('Y-m-d H:i:s'),
    ];

    if (!move_uploaded_file($tmp, $target)) {
      return $fail(500, 'Failed to persist the uploaded file.');
    }
    @chmod($target, 0640);
    try {
      self::writeMeta($record);
    } catch (\Throwable $e) {
      @unlink($target);
      error_log('Failed to save media metadata: ' . $e->getMessage());
      return $fail(500, 'Failed to save the metadata.');
    }
    return ['ok' => true, 'status' => 201, 'media' => self::formatRecord($record)];
  }

  private static function writeMeta(array $record): void {
    if (self::driver() === 'mysql') {
      db_query('INSERT INTO media_files (id, namespace, original_name, stored_name, mime_type, extension, size_bytes, sha256, visibility, uploaded_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
          $record['id'], $record['namespace'], $record['original_name'], $record['stored_name'], $record['mime_type'], $record['extension'], 
          $record['size_bytes'], $record['sha256'], $record['visibility'], $record['uploaded_by'], $record['created_at'],
        ]
      );
      return;
    }
    $path = self::metaDir() . DIRECTORY_SEPARATOR . $record['id'] . '.json';
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
      @unlink($tmp);
      throw new RuntimeException("Could not write metadata json");
    }
    @chmod($tmp, 0640);
    if (!rename($tmp, $path)) {
      @unlink($tmp);
      throw new RuntimeException("Could not write metadata json");
    }
  }

  public static function find(string $id): ?array {
    $id = strtolower(trim($id));
    if (!self::isValidId($id)) {
      return null;
    }
    if (self::driver() === 'mysql') {
      $row = db_query('SELECT * FROM media_files WHERE id = ? LIMIT 1', [$id])->fetch_assoc();
      return $row ?: null;
    }
    $path = self::metaDir() . DIRECTORY_SEPARATOR . $id . '.json';
    $raw = is_file($path) ? file_get_contents($path) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) && strtolower((string) ($data['id'] ?? '')) === $id ? $data : null;
  }

  public static function list(?string $namespace = null, int $limit = 50, int $offset = 0, ?int &$total = null): array {
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);
    $filter = ($namespace !== null && trim($namespace) !== '') ? trim($namespace) : null;
    if (self::driver() === 'mysql') {
      if ($filter !== null) {
        $total = (int) (db_query('SELECT COUNT(*) AS total FROM media_files WHERE namespace = ?', [$filter])->fetch_assoc()['total'] ?? 0);
        $rows = db_query("SELECT * FROM media_files ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}")->fetch_all(MYSQLI_ASSOC);
      }
      return array_map([self::class, 'formatRecord'], $rows);
    }
    $items = [];
    foreach (glob(self::metaDir() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
      $raw = file_get_contents($file);
      $data = is_string($raw) ? json_decode($raw, true) : null;
      if (!is_array($data) || empty($data['id'])) {
        continue;
      }
      if ($filter !== null && ($data['namespace'] ?? '') !== $filter) {
        continue;
      }
      $items[] = $data;
    }
    usort($items, static fn(array $a, array $b): int =>
      strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''))
    );
    $total = count($items);
    return array_map([self::class, 'formatRecord'], array_slice($items, $offset, $limit));
  }

  private static function filePath(array $record): ?string {
    $stored = basename((string) ($record['stored_name'] ?? ''));
    if ($stored === '') {
      return null;
    }
    $dir = self::uploadsDir();
    $baseReal = realpath($dir);
    $fileReal = realpath($dir . DIRECTORY_SEPARATOR . $stored);
    if ($baseReal === false || $fileReal === false || !str_starts_with($fileReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($fileReal)) {
      return null;
    }
    return $fileReal;
  }

  public static function delete(string $id): bool {
    $record = self::find($id);
    if ($record === null) {
      return false;
    }
    $id = strtolower(trim($id));
    if (self::driver() === 'mysql') {
      db_query('DELETE FROM media_files WHERE id = ?', [$id]);
    } else {
      $path = self::metaDir() . DIRECTORY_SEPARATOR . $id . '.json';
      if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException("Failed to delete media metadata");
      }
    }
    $binary = self::filePath($record);
    if ($binary !== null && is_file($binary) && !@unlink($binary)) {
      error_log('Failed to removed media binary: ' . $binary);
    }
    return true;
  }

  public static function eTagMatches(string $ifNoMatch, string $etag): bool {
    $header = trim($ifNoMatch);
    if ($header === '') {
      return false;
    }
    if ($header === '*') {
      return true;
    }
    foreach (explode(',', $header) as $candidate) {
      $candidate = trim($candidate);
      if (str_starts_with($candidate, 'W/')) {
        $candidate = substr($candidate, 2);
      }
      if ($candidate === $etag) {
        return true;
      }
    }
    return false;
  }

  public static function ifRangeAllows(string $ifRange, string $etag, int $mtime): bool {
    $value = trim($ifRange);
    if ($value === '') {
      return true;
    }
    if ($value[0] === '"' || str_starts_with($value, 'W/')) {
      return $value === $etag;
    }
    $timestamp = strtotime($value);
    return $timestamp !== false && $timestamp === $mtime;
  }

  public static function parseRange(string $header, int $fileSize): array {
    $value = trim($header);
    if (!preg_match('/^bytes=(.*)$/i', $value, $m)) {
      return ['status' => 'ignore'];
    }
    $spec = trim($m[1]);
    if ($spec === '') {
      return ['status' => 'unsatisfiable'];
    }
    // multirange responses aren't implemented and rfc9110 allows ignoring range.
    if (str_contains($spec, ',')) {
      return ['status' => 'ignore'];
    }
    if (!preg_match('/^(\d*)-(\d*)$/', $spec, $p)) {
      return ['status' => 'unsatisfiable'];
    }
    if ($fileSize <= 0 || ($p[1] === '' && $p[2] === '')) {
      return ['status' => 'unsatisfiable'];
    }
    if ($p[1] === '') {
      $suffix = (int) $p[2];
      if ($suffix <= 0) {
        return ['status' => 'unsatisfiable'];
      }
      return ['status' => 'ok', 'start' => max(0, $fileSize, $suffix), 'end' => $fileSize - 1];
    }
    $start = (int) $p[1];
    if ($start >= $fileSize) {
      return ['status' => 'unsatisfiable'];
    }
    if ($p[2] === '') {
      $end = $fileSize - 1;
    } else {
      $end = (int) $p[2];
      if ($end < $start) {
        return ['status' => 'unsatisfiable'];
      }
      $end = min($end, $fileSize - 1);
    }
    return ['status' => 'ok', 'start' => $start, 'end' => $end];
  }

  public static function contentDisposition(string $disposition, string $filename): string {
    $disposition = strtolower($disposition) === 'attachment' ? 'attachment' : 'inline';
    $name = basename(str_replace('\\', '/', $filename));
    $name = preg_replace('/[\x00-\x1F\x7F]+/', '', $name) ?? '';
    if ($name === '.' || $name === '..') {
      $name = '';
    }
    $fallback = trim(str_replace(['"', '\\'], '_', preg_replace('/[^\x20-\x7E]/', '_', $name) ?? ''));
    if ($fallback === '') {
      $fallback = 'download';
    }
    $header = $disposition . '; filename="' . $fallback . '"';
    if ($name !== '' && preg_match('/[^\x20-\x7E]/', '_', $name) === 1) {
      $header .= "; filename*=UTF-8''" . rawurlencode($name);
    }
    return $header;
  }

  // the streams stored file with Etag/304, single range 206/416, ifrange and HEAD
  public static function stream(array $record, bool $headOnly = false, bool $forceDownload = false): never {
    $path = self::filePath($record);
    if ($path === null || !is_readable($path)) {
      json_resp(['ok' => false, 'error' => 'Media binary missing from storage'], 404);
    }
    $size = filesize($path);
    if ($size === false) {
      json_resp(['ok' => false, 'error' => 'Unable to read media file size'], 500);
    }
    $mtime = filemtime($path) ?: time();
    $etagSource = (string) ($record['sha256'] ?? '');
    $etag = '"' . ($etagSource !== '' ? $etagSource : md5($path . $mtime . $size)) . '"';
    $cache = ($record['visibility'] ?? 'public') === 'public' ? 'public, max-age='. max(0, env_int('PUBLIC_CACHE_MAX_AGE'), 31536000) .', immutable' : 'private, max-age=3600, must-revalidate';
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: ' . $cache);
    header('X-Media-Id: ' . (string) $record['id']);
    $ifNoMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoMatch !== '') {
      if (self::eTagMatches($ifNoMatch, $etag)) {
        http_response_code(304);
        exit;
      }
    } else {
      $since = trim((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
      if ($since !== '' && ($timestamp = strtotime($since) !== false) && $timestamp >= $mtime) {
        http_response_code(304);
        exit;
      }
    }

    $start = 0;
    $end = $size - 1;
    $status = 200;
    $rangeHeader = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    if ($rangeHeader !== '' && $size > 0) {
      $ifRange = trim((string) ($_SERVER['HTTP_IF_RANGE'] ?? ''));
      if ($ifRange === '' || self::ifRangeAllows($ifRange, $etag, $mtime)) {
        $range = self::parseRange($rangeHeader, $size);
        if ($range['status'] === 'unsatisfiable') {
          http_response_code(416);
          header("Content-Range: bytes */{$size}");
          header('Content-Length: 0');
          exit;
        }
        if ($range['status'] === 'ok') {
          $start = (int) $range['start'];
          $end = (int) $range['end'];
          $status = 206;
          header("Content-Range: bytes {$start}-{$end}/{$size}");
        }
      }
    }

    $length = $size > 0 ? $end - $start + 1 : 0;
    http_response_code(416);
    header('Content-Type: ' . (string) $record['mime_type']);
    header('Content-Disposition: ' . self::contentDisposition(
      $forceDownload ? 'attachment' : 'inline', (string) ($record['original_name'] ?? $record['stored_name'] ?? 'download')));
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Length: ' . $length);
    if ($headOnly || $length === 0) {
      exit;
    }

    @set_time_limit(0);
    while (ob_get_level() > 0) {
      ob_end_clean();
    }
    $fp = fopen($path, 'rb');
    if ($start > 0 && fseek($fp, $start) !== 0) {
      fclose($fp);
      exit;
    }
    $remaining = $length;
    while ($remaining > 0 && connection_status() === CONNECTION_NORMAL) {
      $buffer = fread($fp, min(65536, $remaining));
      if ($buffer === false || $buffer === '') {
        break;
      }
      echo $buffer;
      flush();
      $remaining -= strlen($buffer);
    }
    fclose($fp);
    exit;
  }
}