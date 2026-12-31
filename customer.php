<?php

use App\Controllers\CustomerController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new CustomerController(), [
    '/api/customer/readAll' => ['GET|POST', 'readAll'],
    '/api/customer/readById' => ['GET|POST', 'readById'],
    '/api/customer/credits' => ['GET|POST', 'credits'],
    '/api/customer/create' => ['POST', 'create'],
    '/api/customer/update' => ['PUT|POST', 'update'],
    '/api/customer/setCreditLimit' => ['PUT|POST', 'setCreditLimit'],
    '/api/customer/delete' => ['DELETE|POST', 'delete'],
    '/api/customer/active' => ['PUT|POST', 'active'],
    '/api/customer/desactive' => ['PUT|POST', 'desactive'],
]);
