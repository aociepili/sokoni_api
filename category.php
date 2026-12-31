<?php

use App\Controllers\CategoryController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new CategoryController(), [
    '/api/category/readAll' => ['GET|POST', 'readAll'],
    '/api/category/readActive' => ['GET|POST', 'readActive'],
    '/api/category/readById' => ['GET|POST', 'readById'],
    '/api/category/create' => ['POST', 'create'],
    '/api/category/update' => ['PUT|POST', 'update'],
    '/api/category/delete' => ['DELETE|POST', 'delete'],
    '/api/category/active' => ['PUT|POST', 'active'],
    '/api/category/desactive' => ['PUT|POST', 'desactive'],
]);
