<?php

namespace App\Models;

class Category extends Model
{
    private const FIELDS = ['name', 'description', 'image'];

    /** Liste à plat : parent_id permet de reconstruire l'arbre */
    public function getAll(array $actor, bool $activeOnly = false): array
    {
        return $this->all(
            "SELECT * FROM categories WHERE shop_id = :shop_id" . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY name",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function getById(array $actor, array $params): array
    {
        return $this->find($actor, $this->requiredId($params));
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['name']) + $this->only($params, self::FIELDS);
        $data['parent_id'] = $this->parentId($actor, $params);
        $this->checkUnique($actor, $data['name'], $data['parent_id']);
        return $this->insert('categories', $data + ['shop_id' => $actor['shop_id']]);
    }

    public function update(array $actor, array $params): void
    {
        $category = $this->find($actor, $this->requiredId($params));
        $id = (int) $category['id'];
        $data = $this->only($params, self::FIELDS);
        if (array_key_exists('name', $data) && $data['name'] === null) {
            $this->invalid("Le champ name ne peut pas être vide");
        }
        if (array_key_exists('parent_id', $params)) {
            $data['parent_id'] = $this->parentId($actor, $params);
            $this->checkNoLoop($id, $data['parent_id']);
        }

        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $category['parent_id'];
        $this->checkUnique($actor, $data['name'] ?? $category['name'], $parentId, $id);
        $this->updateById('categories', $id, $data);
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $category = $this->find($actor, $this->requiredId($params));
        $this->updateById('categories', (int) $category['id'], ['is_active' => (int) $active]);
    }

    /** Refusé par les clés étrangères si elle contient des produits ou des sous-catégories */
    public function delete(array $actor, array $params): void
    {
        $category = $this->find($actor, $this->requiredId($params));
        $this->run("DELETE FROM categories WHERE id = :id", ['id' => $category['id']]);
    }

    public function find(array $actor, int $id): array
    {
        $category = $this->one(
            "SELECT * FROM categories WHERE id = :id AND shop_id = :shop_id",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $category ?? $this->notFound("Catégorie introuvable");
    }

    private function parentId(array $actor, array $params): ?int
    {
        if (($params['parent_id'] ?? '') === '') {
            return null;
        }
        return (int) $this->find($actor, $this->requiredId($params, 'parent_id'))['id'];
    }

    /** Une catégorie ne peut pas être rangée dans elle-même ou dans une de ses sous-catégories */
    private function checkNoLoop(int $id, ?int $parentId): void
    {
        while ($parentId !== null) {
            if ($parentId === $id) {
                $this->conflict("Une catégorie ne peut pas être rangée dans elle-même");
            }
            $parent = $this->one("SELECT parent_id FROM categories WHERE id = :id", ['id' => $parentId])['parent_id'];
            $parentId = $parent === null ? null : (int) $parent;
        }
    }

    private function checkUnique(array $actor, string $name, $parentId, int $exceptId = 0): void
    {
        if ($this->one(
            "SELECT id FROM categories WHERE shop_id = :shop_id AND name = :name AND parent_id <=> :parent_id AND id <> :id LIMIT 1",
            ['shop_id' => $actor['shop_id'], 'name' => $name, 'parent_id' => $parentId, 'id' => $exceptId]
        )) {
            $this->conflict("Cette catégorie existe déjà à cet endroit");
        }
    }
}
