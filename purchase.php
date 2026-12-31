<?php

use App\Controllers\PurchaseController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new PurchaseController(), [
    '/api/purchase/readAll' => ['GET|POST', 'readAll'],
    '/api/purchase/readById' => ['GET|POST', 'readById'],
    '/api/purchase/create' => ['POST', 'create'],
    '/api/purchase/update' => ['PUT|POST', 'update'],
    '/api/purchase/order' => ['POST', 'order'],
    '/api/purchase/receive' => ['POST', 'receive'],
    '/api/purchase/cancel' => ['POST', 'cancel'],
]);
