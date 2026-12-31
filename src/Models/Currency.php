<?php

namespace App\Models;

class Currency extends Model
{
    public function getAll(bool $activeOnly = false): array
    {
        return $this->all("SELECT * FROM currencies" . ($activeOnly ? " WHERE is_active = 1" : "") . " ORDER BY code");
    }

    public function create(array $params): int
    {
        $data = $this->required($params, ['code', 'name', 'symbol']) + $this->only($params, ['decimal_places']);
        $data['code'] = strtoupper((string) $data['code']);
        if (!preg_match('/^[A-Z]{3}$/', $data['code'])) {
            $this->invalid("Le code de la devise doit contenir 3 lettres (ex : CDF, USD)");
        }
        $data['decimal_places'] = $this->decimals($data['decimal_places'] ?? 2);
        return $this->insert('currencies', $data);
    }

    /** Le code ne change pas : il identifie la devise dans les opérations passées */
    public function update(array $params): void
    {
        $id = $this->find($params);
        $data = $this->only($params, ['name', 'symbol', 'decimal_places']);
        if (array_key_exists('decimal_places', $data)) {
            $data['decimal_places'] = $this->decimals($data['decimal_places']);
        }
        $this->updateById('currencies', $id, $data);
    }

    public function setActive(array $params, bool $active): void
    {
        $id = $this->find($params);
        if (!$active && $this->one("SELECT id FROM shops WHERE currency_id = :id LIMIT 1", ['id' => $id])) {
            $this->conflict("Cette devise est la devise de référence d'une boutique");
        }
        $this->updateById('currencies', $id, ['is_active' => (int) $active]);
    }

    public function checkActive(int $id): void
    {
        if (!$this->one("SELECT id FROM currencies WHERE id = :id AND is_active = 1", ['id' => $id])) {
            $this->invalid("Devise introuvable ou inactive");
        }
    }

    private function find(array $params): int
    {
        $id = $this->requiredId($params);
        if (!$this->one("SELECT id FROM currencies WHERE id = :id", ['id' => $id])) {
            $this->notFound("Devise introuvable");
        }
        return $id;
    }

    // Les montants sont stockés avec 2 décimales
    private function decimals($value): int
    {
        $decimals = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2]]);
        return $decimals !== false ? $decimals : $this->invalid("decimal_places doit être compris entre 0 et 2");
    }
}
