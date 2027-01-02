<?php
declare(strict_types=1);
return [
  'GET' => static fn(): array => [
    'ok'          => true,
    'service'     => 'MSS',
    'version'     => APP_VERSION,
    'status'      => 'running',
    'driver'      => Media::driver(),
    'endpoints'   => [
      'health'  => 'GET /health',
      'list'    => 'GET /api/media',
      'upload'  => 'POST /api/media',
      'head'    => 'HEAD /api/media/{id}',
      'fetch'   => 'GET /api/media/{id}',
      'info'    => 'GET /api/media/{id}/info',
    ],
  ],
];