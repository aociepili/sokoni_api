<?php

use App\Controllers\ExpenseCategoryController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ExpenseCategoryController(), [
    '/api/expense_category/readAll' => ['GET|POST', 'readAll'],
    '/api/expense_category/readActive' => ['GET|POST', 'readActive'],
    '/api/expense_category/create' => ['POST', 'create'],
    '/api/expense_category/update' => ['PUT|POST', 'update'],
    '/api/expense_category/active' => ['PUT|POST', 'active'],
    '/api/expense_category/desactive' => ['PUT|POST', 'desactive'],
]);
