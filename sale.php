<?php

use App\Controllers\SaleController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new SaleController(), [
    '/api/sale/readAll' => ['GET|POST', 'readAll'],
    '/api/sale/readById' => ['GET|POST', 'readById'],
    '/api/sale/create' => ['POST', 'create'],
]);
