<?php

use App\Controllers\ExchangeRateController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new ExchangeRateController(), [
    '/api/exchange_rate/readAll' => ['GET|POST', 'readAll'],
    '/api/exchange_rate/readCurrent' => ['GET|POST', 'readCurrent'],
    '/api/exchange_rate/create' => ['POST', 'create'],
]);
