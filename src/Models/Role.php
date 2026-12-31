<?php

namespace App\Models;

class Role extends Model
{
    // Rôles créés par database/seed.php, communs à toutes les boutiques
    public const SUPER_ADMIN = 'super_admin';
    public const ADMIN = 'admin';

    /** Rôles de la boutique et rôles communs (shop_id NULL) */
    public function getAll(array $actor): array
    {
        return $this->all(
            "SELECT * FROM roles WHERE shop_id = :shop_id OR shop_id IS NULL ORDER BY id DESC",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function getById(array $actor, array $params): array
    {
        $role = $this->find($actor, $this->requiredId($params));
        return $role + ['permissions' => $this->getPermissions((int) $role['id'])];
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['name']) + $this->only($params, ['description']);
        $data['slug'] = $this->slug($data['name']);

        // MySQL accepte plusieurs shop_id NULL dans un index unique : on vérifie aussi les rôles communs
        if ($this->one(
            "SELECT id FROM roles WHERE slug = :slug AND (shop_id = :shop_id OR shop_id IS NULL)",
            ['slug' => $data['slug'], 'shop_id' => $actor['shop_id']]
        )) {
            $this->conflict("Ce rôle existe déjà");
        }
        return $this->insert('roles', $data + ['shop_id' => $actor['shop_id']]);
    }

    public function update(array $actor, array $params): void
    {
        $role = $this->findEditable($actor, $this->requiredId($params));
        $data = $this->only($params, ['name', 'description']);
        if (array_key_exists('name', $data) && $data['name'] === null) {
            $this->invalid("Le champ name ne peut pas être vide");
        }
        $this->updateById('roles', (int) $role['id'], $data);
    }

    public function delete(array $actor, array $params): void
    {
        $role = $this->findEditable($actor, $this->requiredId($params));
        $this->transaction(function () use ($role) {
            $this->run("DELETE FROM role_permissions WHERE role_id = :id", ['id' => $role['id']]);
            $this->run("DELETE FROM roles WHERE id = :id", ['id' => $role['id']]);
        });
    }

    public function addPermission(array $actor, array $params): void
    {
        [$roleId, $permission] = $this->checkPermissionChange($actor, $params);
        $this->insert('role_permissions', ['role_id' => $roleId, 'permission_id' => $permission['id']]);
    }

    public function removePermission(array $actor, array $params): void
    {
        [$roleId, $permission] = $this->checkPermissionChange($actor, $params);
        $stmt = $this->run(
            "DELETE FROM role_permissions WHERE role_id = :role_id AND permission_id = :permission_id",
            ['role_id' => $roleId, 'permission_id' => $permission['id']]
        );
        if ($stmt->rowCount() === 0) {
            $this->notFound("Ce rôle n'a pas cette permission");
        }
    }

    /** On ne peut donner qu'un rôle dont on possède soi-même toutes les permissions */
    public function checkAssignable(array $actor, int $id): void
    {
        $this->find($actor, $id);
        $this->checkCovered($actor, $id);
    }

    public function getCommonId(string $slug): int
    {
        $role = $this->one("SELECT id FROM roles WHERE slug = :slug AND shop_id IS NULL", ['slug' => $slug]);
        if (!$role) {
            $this->conflict("Rôle $slug absent : lancez php database/seed.php");
        }
        return (int) $role['id'];
    }

    private function checkPermissionChange(array $actor, array $params): array
    {
        $role = $this->findEditable($actor, $this->requiredId($params, 'role_id'));
        $permission = $this->one("SELECT id, slug FROM permissions WHERE id = :id", ['id' => $this->requiredId($params, 'permission_id')]);
        if (!$permission) {
            $this->notFound("Permission introuvable");
        }
        if (!in_array($permission['slug'], $actor['permissions'], true)) {
            $this->forbidden("Vous n'avez pas vous-même cette permission");
        }
        return [(int) $role['id'], $permission];
    }

    private function find(array $actor, int $id): array
    {
        $role = $this->one(
            "SELECT * FROM roles WHERE id = :id AND (shop_id = :shop_id OR shop_id IS NULL)",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $role ?? $this->notFound("Rôle introuvable");
    }

    private function findEditable(array $actor, int $id): array
    {
        $role = $this->find($actor, $id);
        if ($role['shop_id'] === null) {
            $this->forbidden("Ce rôle est commun à toutes les boutiques et ne peut pas être modifié");
        }
        $this->checkCovered($actor, $id);
        return $role;
    }

    private function checkCovered(array $actor, int $id): void
    {
        if (array_diff(array_column($this->getPermissions($id), 'slug'), $actor['permissions'])) {
            $this->forbidden("Ce rôle a plus de droits que vous");
        }
    }

    private function getPermissions(int $id): array
    {
        return $this->all(
            "SELECT p.id, p.name, p.slug, p.module FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :id ORDER BY p.slug",
            ['id' => $id]
        );
    }

    private function slug(string $name): string
    {
        $ascii = preg_replace('/[\'"`^~]/', '', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($ascii)), '_');
        return $slug !== '' ? $slug : $this->invalid("Le nom du rôle est invalide");
    }
}
