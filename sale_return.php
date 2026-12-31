<?php

use App\Controllers\SaleReturnController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new SaleReturnController(), [
    '/api/sale_return/readAll' => ['GET|POST', 'readAll'],
    '/api/sale_return/readById' => ['GET|POST', 'readById'],
    '/api/sale_return/create' => ['POST', 'create'],
]);
