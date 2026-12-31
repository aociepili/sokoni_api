<?php

namespace App\Models;

class PaymentMethod extends Model
{
    private const TYPES = ['cash', 'mobile_money', 'bank', 'other'];

    public function getAll(array $actor, bool $activeOnly = false): array
    {
        return $this->all(
            "SELECT * FROM payment_methods WHERE shop_id = :shop_id" . ($activeOnly ? " AND is_active = 1" : "") . " ORDER BY id",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['name', 'code', 'type']);
        if (!in_array($data['type'], self::TYPES, true)) {
            $this->invalid("Le champ type doit être : " . implode(', ', self::TYPES));
        }
        return $this->insert('payment_methods', $data + ['shop_id' => $actor['shop_id']]);
    }

    /** Le type ne change pas : il décide du passage par la caisse */
    public function update(array $actor, array $params): void
    {
        $method = $this->find($actor, $this->requiredId($params));
        $this->updateById('payment_methods', (int) $method['id'], $this->required($params, ['name']));
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $method = $this->find($actor, $this->requiredId($params));
        $this->updateById('payment_methods', (int) $method['id'], ['is_active' => (int) $active]);
    }

    /** Modes de paiement de départ d'une nouvelle boutique */
    public function createDefaults(int $shopId): void
    {
        foreach ([['Espèces', 'CASH', 'cash'], ['Mobile Money', 'MOBILE', 'mobile_money'], ['Banque', 'BANK', 'bank']] as [$name, $code, $type]) {
            $this->insert('payment_methods', ['shop_id' => $shopId, 'name' => $name, 'code' => $code, 'type' => $type]);
        }
    }

    public function find(array $actor, int $id): array
    {
        $method = $this->one(
            "SELECT * FROM payment_methods WHERE id = :id AND shop_id = :shop_id",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $method ?? $this->notFound("Mode de paiement introuvable");
    }
}
