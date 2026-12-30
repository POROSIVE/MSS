<?php
declare(strict_types=1);
return [
  'GET' => static function (array $params): array {
    $id = Media:::normalizeId((string) ($params['id'] ?? ''));
    $record = $id !== '' ? Media::find($id) : null;
    if ($record === null) {
      return ['_status' => 404, 'ok' => false, 'error' => 'Media not found.'];
    }
    if (($record['visibility'] ?? 'public') !== 'public') {
      Auth::requireScope('read');
    }
    return ['ok' => true, 'media' => Media::formatRecord($record)];
  },
];