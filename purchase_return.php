<?php

use App\Controllers\PurchaseReturnController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new PurchaseReturnController(), [
    '/api/purchase_return/readAll' => ['GET|POST', 'readAll'],
    '/api/purchase_return/readById' => ['GET|POST', 'readById'],
    '/api/purchase_return/create' => ['POST', 'create'],
]);
