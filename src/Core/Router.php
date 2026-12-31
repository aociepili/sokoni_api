<?php

namespace App\Core;

class Router
{
    /**
     * Appelle la méthode du contrôleur qui correspond à l'URL.
     *
     * @param array $routes ['/api/role/create' => ['POST', 'create'], ...]
     *                      Plusieurs méthodes HTTP possibles : 'PUT|POST'
     */
    public static function run(string $uri, object $controller, array $routes): void
    {
        if (!isset($routes[$uri])) {
            throw new HttpException("Route non trouvée", ResponseCode::HTTP_NOT_FOUND);
        }
        [$methods, $action] = $routes[$uri];

        if (!in_array($_SERVER['REQUEST_METHOD'], explode('|', $methods), true)) {
            header('Allow: ' . str_replace('|', ', ', $methods));
            throw new HttpException("Méthode non autorisée", ResponseCode::HTTP_METHOD_NOT_ALLOWED);
        }
        $controller->$action();
    }
}
