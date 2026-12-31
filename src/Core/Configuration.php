<?php

namespace App\Core;

class Configuration
{
    # Cryptage de mot de passe
    public const COST = ['cost' => 10];
    public const PASSWORD_MIN = 8;

    # Validité du token user (en secondes)
    public const TOKEN_VALIDITE = 28800;

    private static ?array $env = null;

    public static function isProduction(): bool
    {
        return self::env('APP_ENV') === 'production';
    }

    /** Lit une variable d'environnement, sinon une valeur du fichier .env à la racine */
    public static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        if (self::$env === null) {
            $file = dirname(__DIR__, 2) . '/.env';
            self::$env = [];
            foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [] as $line) {
                if (preg_match('/^\s*(\w+)\s*=(.*)$/', $line, $m)) {
                    self::$env[$m[1]] = trim($m[2]);
                }
            }
        }
        return self::$env[$key] ?? $default;
    }
}
