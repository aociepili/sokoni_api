<?php

namespace App\Middlewares\Php_JWT\Includes;

use App\Core\Configuration;
use RuntimeException;

class Config
{
    /** Clé de signature des tokens (JWT_SECRET dans .env) */
    public static function secret(): string
    {
        $secret = Configuration::env('JWT_SECRET');
        if ($secret === '') {
            throw new RuntimeException('JWT_SECRET est manquant dans le fichier .env');
        }
        return $secret;
    }

    public function formatHeader(): array
    {
        return ['typ' => 'JWT', 'alg' => 'HS256'];
    }
}
