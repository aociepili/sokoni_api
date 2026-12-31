<?php

use App\Controllers\UserController;
use App\Core\Router;

// $uri est défini dans index.php
Router::run($uri, new UserController(), [
    '/api/user/login' => ['POST', 'login'],
    '/api/user/logout' => ['POST', 'logout'],
    '/api/user/me' => ['GET|POST', 'me'],
    '/api/user/readAll' => ['GET|POST', 'readAll'],
    '/api/user/readActive' => ['GET|POST', 'readActive'],
    '/api/user/readById' => ['GET|POST', 'readById'],
    '/api/user/create' => ['POST', 'create'],
    '/api/user/update' => ['PUT|POST', 'update'],
    '/api/user/updateProfile' => ['PUT|POST', 'updateProfile'],
    '/api/user/updatePassword' => ['PUT|POST', 'updatePassword'],
    '/api/user/delete' => ['DELETE|POST', 'delete'],
    '/api/user/active' => ['PUT|POST', 'active'],
    '/api/user/desactive' => ['PUT|POST', 'desactive'],
    '/api/user/addRole' => ['POST', 'addRole'],
    '/api/user/removeRole' => ['DELETE|POST', 'removeRole'],
]);
