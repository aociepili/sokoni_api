<?php

use App\Controllers\ShopController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ShopController(), [
    '/api/shop/readAll' => ['GET|POST', 'readAll'],
    '/api/shop/readActive' => ['GET|POST', 'readActive'],
    '/api/shop/readById' => ['GET|POST', 'readById'],
    '/api/shop/create' => ['POST', 'create'],
    '/api/shop/update' => ['PUT|POST', 'update'],
    '/api/shop/active' => ['PUT|POST', 'active'],
    '/api/shop/desactive' => ['PUT|POST', 'desactive'],
]);
