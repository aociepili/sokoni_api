<?php

use App\Controllers\PaymentMethodController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new PaymentMethodController(), [
    '/api/payment_method/readAll' => ['GET|POST', 'readAll'],
    '/api/payment_method/readActive' => ['GET|POST', 'readActive'],
    '/api/payment_method/create' => ['POST', 'create'],
    '/api/payment_method/update' => ['PUT|POST', 'update'],
    '/api/payment_method/active' => ['PUT|POST', 'active'],
    '/api/payment_method/desactive' => ['PUT|POST', 'desactive'],
]);
