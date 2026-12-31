<?php

namespace App\Models;

/** Unités communes à toutes les boutiques */
class Unit extends Model
{
    public function getAll(bool $activeOnly = false): array
    {
        return $this->all("SELECT * FROM units" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY name");
    }

    public function create(array $params): int
    {
        $data = $this->required($params, ['name', 'abbreviation', 'type']);
        $this->checkUnique($data);
        return $this->insert('units', $data);
    }

    public function update(array $params): void
    {
        $id = $this->find($params);
        $data = $this->only($params, ['name', 'abbreviation', 'type']);
        $this->checkUnique($data, $id);
        $this->updateById('units', $id, $data);
    }

    public function setActive(array $params, bool $active): void
    {
        $this->updateById('units', $this->find($params), ['is_active' => (int) $active]);
    }

    public function checkActive(int $id): void
    {
        if (!$this->one("SELECT id FROM units WHERE id = :id AND is_active = 1", ['id' => $id])) {
            $this->invalid("Unité introuvable ou inactive");
        }
    }

    private function find(array $params): int
    {
        $id = $this->requiredId($params);
        if (!$this->one("SELECT id FROM units WHERE id = :id", ['id' => $id])) {
            $this->notFound("Unité introuvable");
        }
        return $id;
    }

    private function checkUnique(array $data, int $exceptId = 0): void
    {
        if ($this->one(
            "SELECT id FROM units WHERE (name = :name OR abbreviation = :abbreviation) AND id <> :id LIMIT 1",
            ['name' => $data['name'] ?? null, 'abbreviation' => $data['abbreviation'] ?? null, 'id' => $exceptId]
        )) {
            $this->conflict("Une unité a déjà ce nom ou cette abréviation");
        }
    }
}
