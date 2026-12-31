<?php

use App\Controllers\ProductUnitController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ProductUnitController(), [
    '/api/product_unit/create' => ['POST', 'create'],
    '/api/product_unit/update' => ['PUT|POST', 'update'],
    '/api/product_unit/delete' => ['DELETE|POST', 'delete'],
]);
