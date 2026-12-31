<?php

namespace App\Models;

class ExpenseCategory extends Model
{
    private const DEFAULTS = ['Loyer', 'Salaires', 'Transport', 'Eau et électricité', 'Communication', 'Taxes', 'Autres'];

    public function getAll(array $actor, bool $activeOnly = false): array
    {
        return $this->all(
            "SELECT * FROM expense_categories WHERE shop_id = :shop_id" . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY name",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['name']) + $this->only($params, ['description']);
        $this->checkUnique($actor, $data['name']);
        return $this->insert('expense_categories', $data + ['shop_id' => $actor['shop_id']]);
    }

    public function update(array $actor, array $params): void
    {
        $id = (int) $this->find($actor, $this->requiredId($params))['id'];
        $data = $this->only($params, ['name', 'description']);
        if (array_key_exists('name', $data)) {
            if ($data['name'] === null) {
                $this->invalid("Le champ name ne peut pas être vide");
            }
            $this->checkUnique($actor, $data['name'], $id);
        }
        $this->updateById('expense_categories', $id, $data);
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $category = $this->find($actor, $this->requiredId($params));
        $this->updateById('expense_categories', (int) $category['id'], ['is_active' => (int) $active]);
    }

    /** Catégories de départ d'une nouvelle boutique */
    public function createDefaults(int $shopId): void
    {
        foreach (self::DEFAULTS as $name) {
            $this->insert('expense_categories', ['shop_id' => $shopId, 'name' => $name]);
        }
    }

    public function find(array $actor, int $id): array
    {
        $category = $this->one(
            "SELECT * FROM expense_categories WHERE id = :id AND shop_id = :shop_id",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $category ?? $this->notFound("Catégorie de dépense introuvable");
    }

    private function checkUnique(array $actor, string $name, int $exceptId = 0): void
    {
        if ($this->one(
            "SELECT id FROM expense_categories WHERE shop_id = :shop_id AND name = :name AND id <> :id",
            ['shop_id' => $actor['shop_id'], 'name' => $name, 'id' => $exceptId]
        )) {
            $this->conflict("Cette catégorie de dépense existe déjà");
        }
    }
}
