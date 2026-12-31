<?php

use App\Controllers\StockController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new StockController(), [
    '/api/stock/readAll' => ['GET|POST', 'readAll'],
    '/api/stock/readByProduct' => ['GET|POST', 'readByProduct'],
    '/api/stock/movements' => ['GET|POST', 'movements'],
    '/api/stock/adjust' => ['POST', 'adjust'],
]);
