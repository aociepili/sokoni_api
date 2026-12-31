<?php

use App\Controllers\SupplierController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new SupplierController(), [
    '/api/supplier/readAll' => ['GET|POST', 'readAll'],
    '/api/supplier/readById' => ['GET|POST', 'readById'],
    '/api/supplier/accounts' => ['GET|POST', 'accounts'],
    '/api/supplier/create' => ['POST', 'create'],
    '/api/supplier/update' => ['PUT|POST', 'update'],
    '/api/supplier/delete' => ['DELETE|POST', 'delete'],
    '/api/supplier/active' => ['PUT|POST', 'active'],
    '/api/supplier/desactive' => ['PUT|POST', 'desactive'],
]);
