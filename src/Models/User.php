<?php

namespace App\Models;

use App\Core\Configuration;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ResponseCode;
use App\Middlewares\Php_JWT\Classes\JWT;
use App\Middlewares\Php_JWT\Includes\Config;

class User extends Model
{
    // Empreinte d'un mot de passe inconnu, comparée quand le compte n'existe pas
    private const UNKNOWN_HASH = '$2y$10$1JP/f5LeRxyQhzr9TEXZQetcgbdRWGOQE77Zsdct8iH66pUwTu/tO';

    // Le mot de passe n'est jamais renvoyé
    private const COLUMNS = "id, shop_id, name, username, email, phone, avatar, is_active, last_login_at, created_at, updated_at";

    // ---- Connexion ---- //

    public function login(array $params): array
    {
        $data = $this->required($params, ['username']);
        $password = $params['password'] ?? null;
        if (!is_string($password) || $password === '') {
            $this->invalid("Le champ password est obligatoire");
        }

        $attempts = new LoginAttempt();
        $attempts->start($data['username']);

        $user = $this->one(
            "SELECT u.*, s.status AS shop_status, s.timezone FROM users u JOIN shops s ON s.id = u.shop_id WHERE u.username = :username",
            $data
        );
        // Même durée de calcul si le nom n'existe pas, pour ne pas révéler les comptes existants
        $valid = password_verify($password, $user['password'] ?? self::UNKNOWN_HASH);
        if (!$user || !$valid) {
            throw new HttpException("Nom d'utilisateur ou mot de passe incorrect", ResponseCode::HTTP_UNAUTHORIZED);
        }
        $attempts->clear($data['username']);
        if (!$user['is_active'] || $user['shop_status'] !== 'active') {
            $this->forbidden("Compte ou boutique inactif");
        }

        Database::useTimezone($user['timezone']);

        $payload = [
            'id' => (int) $user['id'],
            'jti' => bin2hex(random_bytes(16)),
            'pwd' => $this->passwordMark($user['password'])
        ];
        $token = (new JWT())->generate((new Config())->formatHeader(), $payload, Config::secret(), Configuration::TOKEN_VALIDITE);
        $this->run("UPDATE users SET last_login_at = NOW() WHERE id = :id", ['id' => $user['id']]);

        return ['message' => "Connexion réussie", 'token' => $token, 'data' => $this->getProfile((int) $user['id'])];
    }

    public function logout(array $actor): void
    {
        $this->run("DELETE FROM revoked_tokens WHERE expires_at < UTC_TIMESTAMP()");
        $this->run(
            "INSERT IGNORE INTO revoked_tokens (jti, expires_at) VALUES (:jti, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :ttl SECOND))",
            ['jti' => $actor['jti'], 'ttl' => max(1, $actor['exp'] - time())]
        );
    }

    /** Utilisateur correspondant au token, ou null si la session n'est plus valide */
    public function getSession(array $payload): ?array
    {
        if (!isset($payload['id'], $payload['jti'], $payload['pwd'], $payload['exp'])) {
            return null;
        }
        $user = $this->one(
            "SELECT u.id, u.shop_id, u.name, u.username, u.password, s.timezone
             FROM users u JOIN shops s ON s.id = u.shop_id
             WHERE u.id = :id AND u.is_active = 1 AND s.status = 'active'
               AND NOT EXISTS (SELECT 1 FROM revoked_tokens r WHERE r.jti = :jti)",
            ['id' => $payload['id'], 'jti' => $payload['jti']]
        );
        if (!$user || !hash_equals($this->passwordMark($user['password']), $payload['pwd'])) {
            return null;
        }
        Database::useTimezone($user['timezone']);
        unset($user['password'], $user['timezone']);
        return $user + [
            'permissions' => $this->getPermissions((int) $user['id']),
            'jti' => $payload['jti'],
            'exp' => $payload['exp']
        ];
    }

    public function getProfile(int $id): array
    {
        $user = $this->one("SELECT " . self::COLUMNS . " FROM users WHERE id = :id", ['id' => $id]);
        return $user + ['roles' => $this->getRoles($id), 'permissions' => $this->getPermissions($id)];
    }

    // ---- Gestion des utilisateurs de la boutique ---- //

    public function getAll(array $actor, bool $activeOnly = false): array
    {
        return $this->all(
            "SELECT " . self::COLUMNS . " FROM users WHERE shop_id = :shop_id" . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY id DESC",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $this->checkInShop($actor, $id);
        return $this->getProfile($id);
    }

    public function create(array $actor, array $params): int
    {
        $roleId = $this->requiredId($params, 'role_id');
        (new Role())->checkAssignable($actor, $roleId);

        return $this->transaction(fn() => $this->createInShop((int) $actor['shop_id'], $roleId, $params));
    }

    /** Crée l'utilisateur et lui donne son rôle ; à appeler dans une transaction */
    public function createInShop(int $shopId, int $roleId, array $params): int
    {
        $data = $this->required($params, ['name', 'username']) + $this->only($params, ['email', 'phone', 'avatar']);
        $this->checkEmail($data);
        $this->checkUsername($data['username']);

        $id = $this->insert('users', $data + ['shop_id' => $shopId, 'password' => $this->hashPassword($params)]);
        $this->insert('user_roles', ['user_id' => $id, 'role_id' => $roleId]);
        return $id;
    }

    public function update(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->checkManageable($actor, $id);

        $data = $this->only($params, ['name', 'username', 'email', 'phone', 'avatar']);
        foreach (['name', 'username'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $this->invalid("Le champ $field ne peut pas être vide");
            }
        }
        $this->checkEmail($data);
        if (isset($data['username'])) {
            $this->checkUsername($data['username'], $id);
        }
        $this->updateById('users', $id, $data);
    }

    /** Ses propres coordonnées, sans permission. Le nom d'utilisateur, les rôles et l'accès restent à l'administrateur. */
    public function updateProfile(array $actor, array $params): void
    {
        $data = $this->only($params, ['name', 'email', 'phone']);
        if (array_key_exists('name', $data) && $data['name'] === null) {
            $this->invalid("Le champ name ne peut pas être vide");
        }
        $this->checkEmail($data);
        $this->updateById('users', (int) $actor['id'], $data);
    }

    /** Son propre mot de passe : l'ancien est exigé. Celui d'un autre : permission user.update */
    public function updatePassword(array $actor, array $params): void
    {
        $id = isset($params['id']) ? $this->requiredId($params) : (int) $actor['id'];

        if ($id === (int) $actor['id']) {
            $current = $this->one("SELECT password FROM users WHERE id = :id", ['id' => $id]);
            $old = $params['old_password'] ?? null;
            if (!is_string($old) || !password_verify($old, $current['password'])) {
                $this->invalid("L'ancien mot de passe est incorrect");
            }
        } else {
            if (!in_array('user.update', $actor['permissions'], true)) {
                $this->forbidden("Accès refusé : permission user.update requise");
            }
            $this->checkManageable($actor, $id);
        }
        $this->updateById('users', $id, ['password' => $this->hashPassword($params)]);
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $id = $this->requiredId($params);
        $this->checkNotSelf($actor, $id);
        $this->checkManageable($actor, $id);
        $this->updateById('users', $id, ['is_active' => (int) $active]);
    }

    public function delete(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->checkNotSelf($actor, $id);
        $this->checkManageable($actor, $id);

        // Refusé par les clés étrangères si l'utilisateur a déjà travaillé : il faut alors le désactiver
        $this->transaction(function () use ($id) {
            $this->run("DELETE FROM user_roles WHERE user_id = :id", ['id' => $id]);
            $this->run("DELETE FROM users WHERE id = :id", ['id' => $id]);
        });
    }

    // ---- Rôles d'un utilisateur ---- //

    public function addRole(array $actor, array $params): void
    {
        [$id, $roleId] = $this->checkRoleChange($actor, $params);
        $this->insert('user_roles', ['user_id' => $id, 'role_id' => $roleId]);
    }

    public function removeRole(array $actor, array $params): void
    {
        [$id, $roleId] = $this->checkRoleChange($actor, $params);
        $stmt = $this->run("DELETE FROM user_roles WHERE user_id = :user_id AND role_id = :role_id", ['user_id' => $id, 'role_id' => $roleId]);
        if ($stmt->rowCount() === 0) {
            $this->notFound("Cet utilisateur n'a pas ce rôle");
        }
    }

    private function checkRoleChange(array $actor, array $params): array
    {
        $id = $this->requiredId($params, 'user_id');
        $roleId = $this->requiredId($params, 'role_id');
        $this->checkNotSelf($actor, $id);
        $this->checkManageable($actor, $id);
        (new Role())->checkAssignable($actor, $roleId);
        return [$id, $roleId];
    }

    private function getRoles(int $id): array
    {
        return $this->all(
            "SELECT r.id, r.name, r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id",
            ['id' => $id]
        );
    }

    private function getPermissions(int $id): array
    {
        return $this->run(
            "SELECT DISTINCT p.slug FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = :id ORDER BY p.slug",
            ['id' => $id]
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    // ---- Contrôles ---- //

    private function checkInShop(array $actor, int $id): void
    {
        if (!$this->one("SELECT id FROM users WHERE id = :id AND shop_id = :shop_id", ['id' => $id, 'shop_id' => $actor['shop_id']])) {
            $this->notFound("Utilisateur introuvable");
        }
    }

    /** On ne gère pas un utilisateur qui a plus de droits que soi */
    private function checkManageable(array $actor, int $id): void
    {
        $this->checkInShop($actor, $id);
        if (array_diff($this->getPermissions($id), $actor['permissions'])) {
            $this->forbidden("Cet utilisateur a plus de droits que vous");
        }
    }

    private function checkNotSelf(array $actor, int $id): void
    {
        if ($id === (int) $actor['id']) {
            $this->conflict("Vous ne pouvez pas faire cette opération sur votre propre compte");
        }
    }

    private function checkUsername(string $username, int $exceptId = 0): void
    {
        if ($this->one("SELECT id FROM users WHERE username = :username AND id <> :id", ['username' => $username, 'id' => $exceptId])) {
            $this->conflict("Ce nom d'utilisateur est déjà pris");
        }
    }

    private function hashPassword(array $params): string
    {
        $password = $params['password'] ?? null;
        if (!is_string($password) || strlen($password) < Configuration::PASSWORD_MIN) {
            $this->invalid("Le mot de passe doit contenir au moins " . Configuration::PASSWORD_MIN . " caractères");
        }
        return password_hash($password, PASSWORD_BCRYPT, Configuration::COST);
    }

    /** Empreinte placée dans le token : changer de mot de passe invalide les anciens tokens */
    private function passwordMark(string $hash): string
    {
        return substr(hash_hmac('sha256', $hash, Config::secret()), 0, 16);
    }
}
