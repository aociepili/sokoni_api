<?php

use App\Controllers\ExpenseController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ExpenseController(), [
    '/api/expense/readAll' => ['GET|POST', 'readAll'],
    '/api/expense/readById' => ['GET|POST', 'readById'],
    '/api/expense/create' => ['POST', 'create'],
    '/api/expense/pay' => ['PUT|POST', 'pay'],
    '/api/expense/cancel' => ['PUT|POST', 'cancel'],
]);
