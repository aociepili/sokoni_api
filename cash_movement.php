<?php

use App\Controllers\CashMovementController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new CashMovementController(), [
    '/api/cash_movement/readAll' => ['GET|POST', 'readAll'],
    '/api/cash_movement/create' => ['POST', 'create'],
    '/api/cash_movement/cancel' => ['PUT|POST', 'cancel'],
]);
