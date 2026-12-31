<?php

use App\Controllers\RoleController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new RoleController(), [
    '/api/role/readAll' => ['GET|POST', 'readAll'],
    '/api/role/readById' => ['GET|POST', 'readById'],
    '/api/role/create' => ['POST', 'create'],
    '/api/role/update' => ['PUT|POST', 'update'],
    '/api/role/delete' => ['DELETE|POST', 'delete'],
    '/api/role/addPermission' => ['POST', 'addPermission'],
    '/api/role/removePermission' => ['DELETE|POST', 'removePermission'],
]);
