<?php
declare(strict_types=1);
return [
  // this list media with any valid keys, sorted from newest
  'GET' => static function (): array {
    Auth::requireScope('read');
    $invalid = static fn(string $message): array => ['_status' => 422, 'ok' => false, 'error' => $message];
    $namespace = null;
    if (array_key_exists('namespace', $_GET)) {
      if (!is_string($_GET['namespace'])) {
        return $invalid('Invalid namespace');
      }
      if (trim($_GET['namespace']) !== '') {
        $ns = Media::validateNamespace($_GET['namespace']);
        if (!$ns['ok']) {
          return $invalid((string) $ns['error']);
        }
        $namespace = (string) $ns['value'];
      }
    }

    $limit = 50;
    if (array_key_exists('limit', $_GET)) {
      $raw = $_GET['limit'];
      if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,2}$/', trim($raw)) !== 1 || (int) trim($raw) > 100) {
        return $invalid('Invalid limit.');
      }
      $limit = (int) trim($raw);
    }
    $offset = 0;
    if (array_key_exists('offset', $_GET)) {
      $raw = $_GET['offset'];
      if (!is_string($raw) || preg_match('/^(?:0|[1-9][0-9]{0,17})$/', trim($raw)) !== 1) {
        return $invalid('Invalid offset.');
      }
      $offset = (int) trim($raw);
    }
    $total = 0;
    $items = Media::list($namespace, $limit, $offset, $total);
    return [
      'ok'        => true,
      'total'     => $total,
      'count'     => count($items),
      'limit'     => $limit,
      'offset'    => $offset,
      'has_more'  => ($offset + count($items)) < $total,
      'items'     => $items,
    ];
  },
  // upload one file on the 'file' field, only possible with write access
  'POST' => static function (): array {
    $identity = Auth::requireScope('write');
    $contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
    if (preg_match('/^multipart\/form-data(?:\s*;|$)/', $contentType) !== 1) {
      return ['_status' => 415, 'ok' => false, 'error' => 'Content-Type must be a multipart/form-data.'];
    }
    if (empty($_FILES) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
      return ['_status' => 413, 'ok' => false, 'error' => 'Request payload exceed PHP post_max_size limit.'];
    }
    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
      return ['_status' => 400, 'ok' => false, 'error' => 'Missing "file" from the multipart form field.'];
    }
    $namespace = $_POST['namespace'] ?? '';
    if (!is_string($namespace)) {
      return ['_status' => 422, 'ok' => false, 'error' => 'Invalid namespace.'];
    }
    $visibility = $_POST['visibility'] ?? '';
    if (!is_string($visibility)) {
      return ['_status' => 422, 'ok' => false, 'error' => 'Invalid visibility.'];
    }
    $result = Media::upload($_FILES['file'], $namespace, $visibility, (string) ($identity['label'] ?? 'website'));
    if (!$result['ok']) {
      return ['_status' => (int) ($result['status'] ?? 400), 'ok' => false, 'error' => (string) ($result['error'] ?? 'Upload failed.')];
    }
    return ['_status' => 201, 'ok' => true, 'media' => $result['media']];
  },
];