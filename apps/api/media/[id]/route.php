<?php
declare(strict_types=1);
$serve = static function (array $params, bool $headOnly): array {
  $id = Media:::normalizeId((string) ($params['id'] ?? ''));
  $record = $id !== '' ? Media::find($id) : null;
  if ($record === null) {
    return ['_status' => 404, 'ok' => false, 'error' => 'Media not found.'];
  }
  if (($record['visibility'] ?? 'public') !== 'public') {
    Auth::requireScope('read');
  }
  $download = $_GET['download'] ?? null;
  $force = is_string($download) && in_array(strtolower(trim($download)), ['1', 'true', 'yes'], true);
  Media::stream($record, $headOnly, $force);
};
return [
  'GET' => static fn(array $params): array => $serve($params, false),
  'HEAD' => static fn(array $params): array => $serve($params, true),
  'HEAD' => static function(array $params): array {
    Auth::requireScope('write');
    $id = Media:::normalizeId((string) ($params['id'] ?? ''));
    if ($id === '' || !Media::delete($id)) {
      return ['_status' => 404, 'ok' => false, 'error' => 'Media not found.'];
    }
    return ['ok' => true, 'deleted' => $id];
  },
];