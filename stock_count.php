<?php

use App\Controllers\StockCountController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new StockCountController(), [
    '/api/stock_count/readAll' => ['GET|POST', 'readAll'],
    '/api/stock_count/readById' => ['GET|POST', 'readById'],
    '/api/stock_count/create' => ['POST', 'create'],
    '/api/stock_count/saveItems' => ['PUT|POST', 'saveItems'],
    '/api/stock_count/removeItem' => ['DELETE|POST', 'removeItem'],
    '/api/stock_count/validate' => ['POST', 'validate'],
    '/api/stock_count/cancel' => ['POST', 'cancel'],
]);
