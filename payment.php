<?php

use App\Controllers\PaymentController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new PaymentController(), [
    '/api/payment/readAll' => ['GET|POST', 'readAll'],
    '/api/payment/readById' => ['GET|POST', 'readById'],
    '/api/payment/payCustomer' => ['POST', 'payCustomer'],
    '/api/payment/paySupplier' => ['POST', 'paySupplier'],
    '/api/payment/cancel' => ['POST', 'cancel'],
]);
