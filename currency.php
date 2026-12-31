<?php

use App\Controllers\CurrencyController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new CurrencyController(), [
    '/api/currency/readAll' => ['GET|POST', 'readAll'],
    '/api/currency/readActive' => ['GET|POST', 'readActive'],
    '/api/currency/create' => ['POST', 'create'],
    '/api/currency/update' => ['PUT|POST', 'update'],
    '/api/currency/active' => ['PUT|POST', 'active'],
    '/api/currency/desactive' => ['PUT|POST', 'desactive'],
]);
