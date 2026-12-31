<?php

use App\Controllers\ProductController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ProductController(), [
    '/api/product/readAll' => ['GET|POST', 'readAll'],
    '/api/product/readById' => ['GET|POST', 'readById'],
    '/api/product/readByBarcode' => ['GET|POST', 'readByBarcode'],
    '/api/product/priceHistory' => ['GET|POST', 'priceHistory'],
    '/api/product/create' => ['POST', 'create'],
    '/api/product/update' => ['PUT|POST', 'update'],
    '/api/product/uploadImage' => ['POST', 'uploadImage'],
    '/api/product/deleteImage' => ['DELETE|POST', 'deleteImage'],
    '/api/product/delete' => ['DELETE|POST', 'delete'],
    '/api/product/restore' => ['POST', 'restore'],
    '/api/product/active' => ['PUT|POST', 'active'],
    '/api/product/desactive' => ['PUT|POST', 'desactive'],
]);
