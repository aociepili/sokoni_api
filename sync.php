<?php

use App\Controllers\SyncController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new SyncController(), [
    '/api/sync/pull' => ['GET|POST', 'pull'],
    '/api/sync/push' => ['POST', 'push'],
    '/api/sync/conflicts' => ['GET|POST', 'conflicts'],
    '/api/sync/resolve' => ['PUT|POST', 'resolve'],
    '/api/sync/failures' => ['GET|POST', 'failures'],
    '/api/sync/devices' => ['GET|POST', 'devices'],
    '/api/sync/activeDevice' => ['PUT|POST', 'activeDevice'],
    '/api/sync/desactiveDevice' => ['PUT|POST', 'desactiveDevice'],
]);
