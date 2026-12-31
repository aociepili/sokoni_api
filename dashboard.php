<?php

use App\Controllers\DashboardController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new DashboardController(), [
    '/api/dashboard/summary' => ['GET|POST', 'summary'],
    '/api/dashboard/evolution' => ['GET|POST', 'evolution'],
    '/api/dashboard/topProducts' => ['GET|POST', 'topProducts'],
    '/api/dashboard/expenses' => ['GET|POST', 'expenses'],
]);
