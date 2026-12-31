<?php

use App\Controllers\PermissionController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new PermissionController(), [
    '/api/permission/readAll' => ['GET|POST', 'readAll'],
]);
