<?php

namespace App\Middlewares;

use App\Core\HttpException;
use App\Core\ResponseCode;
use App\Middlewares\Php_JWT\Authentification;
use App\Models\User;

class Connexion
{
    /**
     * Vérifie le token puis relit l'utilisateur en base : une désactivation, un
     * changement de mot de passe ou de rôle prend donc effet immédiatement.
     *
     * @return array id, shop_id, name, username, permissions, jti, exp
     */
    public function verifAcces(string ...$permissions): array
    {
        $payload = json_decode((new Authentification())->authentification(), true);
        $user = (new User())->getSession($payload);

        if ($user === null) {
            throw new HttpException("Votre session n'est plus valide, veuillez vous reconnecter", ResponseCode::HTTP_UNAUTHORIZED);
        }
        foreach ($permissions as $permission) {
            if (!in_array($permission, $user['permissions'], true)) {
                throw new HttpException("Accès refusé : permission $permission requise", ResponseCode::HTTP_FORBIDDEN);
            }
        }
        return $user;
    }
}
