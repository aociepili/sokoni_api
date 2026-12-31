<?php

use App\Controllers\UnitController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new UnitController(), [
    '/api/unit/readAll' => ['GET|POST', 'readAll'],
    '/api/unit/readActive' => ['GET|POST', 'readActive'],
    '/api/unit/create' => ['POST', 'create'],
    '/api/unit/update' => ['PUT|POST', 'update'],
    '/api/unit/active' => ['PUT|POST', 'active'],
    '/api/unit/desactive' => ['PUT|POST', 'desactive'],
]);
