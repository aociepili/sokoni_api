<?php

namespace App\Core;

use PDO;

class Database
{
    private static ?PDO $conn = null;

    /** Les dates sont écrites et lues à l'heure de la boutique, quel que soit le réglage du serveur */
    public static function useTimezone(string $timezone): void
    {
        $offset = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('P');
        (new self())->getConnection()->exec("SET SESSION time_zone = '$offset'");
    }

    /** Connexion partagée : une transaction peut ainsi couvrir plusieurs modèles */
    public function getConnection(): PDO
    {
        if (self::$conn === null) {
            $host = Configuration::env('DB_HOST', 'localhost');
            $port = Configuration::env('DB_PORT', '3306');
            $db = Configuration::env('DB_NAME');
            $user = Configuration::env('DB_USER');
            $pass = Configuration::env('DB_PASS');
            $charset = 'utf8mb4';

            $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=$charset";
            $conn = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);

            // Refuser les valeurs invalides au lieu de les tronquer en silence
            $conn->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
            self::$conn = $conn;
        }
        return self::$conn;
    }
}
