<?php

use App\Controllers\CashSessionController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new CashSessionController(), [
    '/api/cash_session/current' => ['GET|POST', 'current'],
    '/api/cash_session/readAll' => ['GET|POST', 'readAll'],
    '/api/cash_session/readById' => ['GET|POST', 'readById'],
    '/api/cash_session/open' => ['POST', 'open'],
    '/api/cash_session/close' => ['POST', 'close'],
]);
