<?php

namespace App\Models;

use App\Core\HttpException;
use App\Core\ResponseCode;

/**
 * Freine la recherche de mots de passe. Un compte n'est bloqué que pour l'adresse qui se trompe :
 * personne ne peut donc bloquer le compte d'un autre à distance.
 */
class LoginAttempt extends Model
{
    private const MINUTES = 15;
    private const MAX_PER_USER = 5;
    private const MAX_PER_IP = 30;

    /** À appeler avant de vérifier le mot de passe : compte l'essai, ou refuse avec 429 */
    public function start(string $username): void
    {
        $this->run("DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL " . self::MINUTES . " MINUTE");
        $key = $this->key($username);
        $id = $this->insert('login_attempts', $key + ['attempted_at' => $this->one("SELECT UTC_TIMESTAMP() AS now")['now']]);

        // L'essai est inscrit avant d'être compté : des essais simultanés ne passent pas la limite
        $count = $this->one(
            "SELECT COUNT(*) AS by_ip, COALESCE(SUM(username_hash = :username_hash), 0) AS by_user,
                    :minutes * 60 - TIMESTAMPDIFF(SECOND, MIN(attempted_at), UTC_TIMESTAMP()) AS wait
             FROM login_attempts WHERE ip_address = :ip_address AND id <= :id",
            $key + ['minutes' => self::MINUTES, 'id' => $id]
        );
        if ((int) $count['by_user'] > self::MAX_PER_USER || (int) $count['by_ip'] > self::MAX_PER_IP) {
            $this->run("DELETE FROM login_attempts WHERE id = :id", ['id' => $id]);
            header('Retry-After: ' . max(1, (int) $count['wait']));
            throw new HttpException(
                "Trop d'essais de connexion : réessayez dans " . self::MINUTES . " minutes",
                ResponseCode::HTTP_TOO_MANY_REQUESTS
            );
        }
    }

    /** Connexion réussie : oublie les essais de ce compte depuis cette adresse */
    public function clear(string $username): void
    {
        $this->run("DELETE FROM login_attempts WHERE username_hash = :username_hash AND ip_address = :ip_address", $this->key($username));
    }

    private function key(string $username): array
    {
        return ['username_hash' => hash('sha256', strtolower($username)), 'ip_address' => $_SERVER['REMOTE_ADDR'] ?? ''];
    }
}
