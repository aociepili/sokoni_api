<?php

namespace App\Models;

/** Conditionnements d'un produit : 1 carton = conversion_factor unités de base */
class ProductUnit extends Model
{
    public function getByProduct(int $productId): array
    {
        return $this->all(
            "SELECT pu.*, u.name AS unit_name, u.abbreviation FROM product_units pu JOIN units u ON u.id = pu.unit_id
             WHERE pu.product_id = :id ORDER BY pu.conversion_factor",
            ['id' => $productId]
        );
    }

    public function create(array $actor, array $params): int
    {
        $this->checkCostAccess($actor, $params);
        $productId = $this->requiredId($params, 'product_id');
        $unitId = $this->requiredId($params, 'unit_id');
        (new Unit())->checkActive($unitId);
        $data = $this->values($params + ['conversion_factor' => null, 'selling_price' => null]);

        return $this->transaction(function () use ($actor, $productId, $unitId, $data) {
            $product = (new Product())->find($actor, $productId, true);
            if ((int) $product['base_unit_id'] === $unitId) {
                $this->invalid("C'est déjà l'unité de base du produit");
            }
            if ($this->one("SELECT id FROM product_units WHERE product_id = :product_id AND unit_id = :unit_id", ['product_id' => $productId, 'unit_id' => $unitId])) {
                $this->conflict("Ce produit a déjà un conditionnement avec cette unité");
            }
            $this->prepare($actor, $productId, $data);
            $this->touchProduct($productId);
            return $this->insert('product_units', $data + ['product_id' => $productId, 'unit_id' => $unitId]);
        });
    }

    public function update(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->checkCostAccess($actor, $params);
        $data = $this->values($params);
        $this->transaction(function () use ($actor, $id, $data) {
            $productId = $this->findProductId($actor, $id);
            (new Product())->find($actor, $productId, true);
            $this->prepare($actor, $productId, $data, $id);
            $this->updateById('product_units', $id, $data);
            $this->touchProduct($productId);
        });
    }

    /** Refusé par les clés étrangères s'il a déjà servi à une vente ou un achat */
    public function delete(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $productId = $this->findProductId($actor, $id);
        $this->run("DELETE FROM product_units WHERE id = :id", ['id' => $id]);
        $this->touchProduct($productId);
    }

    /** Les appareils hors connexion rechargent les produits modifiés, conditionnements compris */
    private function touchProduct(int $productId): void
    {
        $this->run("UPDATE products SET updated_at = NOW() WHERE id = :id", ['id' => $productId]);
    }

    private function values(array $params): array
    {
        $data = $this->only($params, ['barcode']);
        foreach (['conversion_factor', 'purchase_price', 'selling_price'] as $field) {
            if (array_key_exists($field, $params)) {
                $data[$field] = $this->decimal($params, $field, 11, 4);
            }
        }
        if (isset($data['conversion_factor']) && (float) $data['conversion_factor'] <= 0) {
            $this->invalid("Le champ conversion_factor doit être supérieur à 0");
        }
        if (isset($params['is_default'])) {
            $data['is_default'] = $this->bool($params, 'is_default');
        }
        return $data;
    }

    private function prepare(array $actor, int $productId, array $data, int $exceptId = 0): void
    {
        if (isset($data['barcode'])) {
            (new Product())->checkBarcode($actor, (string) $data['barcode'], 0, $exceptId);
        }
        // Un seul conditionnement par défaut
        if (!empty($data['is_default'])) {
            $this->run("UPDATE product_units SET is_default = 0 WHERE product_id = :id", ['id' => $productId]);
        }
    }

    private function findProductId(array $actor, int $id): int
    {
        $row = $this->one(
            "SELECT p.id FROM product_units pu JOIN products p ON p.id = pu.product_id
             WHERE pu.id = :id AND p.shop_id = :shop_id AND p.deleted_at IS NULL",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return (int) ($row ?? $this->notFound("Conditionnement introuvable"))['id'];
    }
}
