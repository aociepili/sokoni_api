<?php

namespace App\Models;

use App\Core\Image;
use App\Core\Offline;

/** Les prix sont dans la devise de référence de la boutique, par unité de base */
class Product extends Model
{
    private const SELECT = "SELECT p.*, c.name AS category_name, u.name AS base_unit_name, u.abbreviation AS base_unit_abbreviation
                            FROM products p
                            JOIN units u ON u.id = p.base_unit_id
                            LEFT JOIN categories c ON c.id = p.category_id";

    /** Filtres facultatifs : search (nom, sku, code-barres), category_id, active, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $where = "p.shop_id = :shop_id AND p.deleted_at IS NULL";
        $bind = ['shop_id' => $actor['shop_id']];

        $search = $this->only($params, ['search'])['search'] ?? null;
        if ($search !== null) {
            $where .= " AND (p.name LIKE :search OR p.sku LIKE :search OR p.barcode LIKE :search)";
            $bind['search'] = $this->like($search);
        }
        if (isset($params['category_id'])) {
            $where .= " AND p.category_id = :category_id";
            $bind['category_id'] = $this->requiredId($params, 'category_id');
        }
        if (isset($params['active'])) {
            $where .= " AND p.is_active = :active";
            $bind['active'] = $this->bool($params, 'active');
        }

        $result = $this->paginate(self::SELECT . " WHERE $where", "p.name, p.id", $bind, $params);
        $result['data'] = $this->hideCosts($actor, $result['data']);
        return $result;
    }

    public function getById(array $actor, array $params): array
    {
        return $this->withUnits($actor, $this->find($actor, $this->requiredId($params)));
    }

    /** product_unit_id indique le conditionnement scanné, ou null pour l'unité de base */
    public function getByBarcode(array $actor, array $params): array
    {
        $barcode = $this->required($params, ['barcode'])['barcode'];
        $found = $this->one(
            "SELECT id AS product_id, NULL AS product_unit_id FROM products
             WHERE shop_id = :shop_id AND barcode = :barcode AND deleted_at IS NULL
             UNION ALL
             SELECT p.id, pu.id FROM product_units pu JOIN products p ON p.id = pu.product_id
             WHERE p.shop_id = :shop_id AND pu.barcode = :barcode AND p.deleted_at IS NULL
             LIMIT 1",
            ['shop_id' => $actor['shop_id'], 'barcode' => $barcode]
        );
        if (!$found) {
            $this->notFound("Aucun produit avec ce code-barres");
        }
        return ['product_unit_id' => $found['product_unit_id']] + $this->withUnits($actor, $this->find($actor, (int) $found['product_id']));
    }

    public function getPriceHistory(array $actor, array $params): array
    {
        $product = $this->find($actor, $this->requiredId($params));
        return $this->hideCosts($actor, $this->all(
            "SELECT h.*, u.name AS changed_by_name FROM product_price_histories h JOIN users u ON u.id = h.changed_by
             WHERE h.product_id = :id ORDER BY h.id DESC",
            ['id' => $product['id']]
        ));
    }

    /** Sans sku, un code est attribué automatiquement */
    public function create(array $actor, array $params): int
    {
        $this->checkCostAccess($actor, $params);
        $data = $this->required($params, ['name']) + $this->only($params, ['sku', 'barcode', 'description']);
        $data['base_unit_id'] = $this->requiredId($params, 'base_unit_id');
        (new Unit())->checkActive($data['base_unit_id']);
        $data['category_id'] = $this->categoryId($actor, $params);
        $data['selling_price'] = $this->decimal($params, 'selling_price', 11, 4);
        $data['purchase_price'] = isset($params['purchase_price']) ? $this->decimal($params, 'purchase_price', 11, 4) : '0';
        $data['min_stock'] = isset($params['min_stock']) ? $this->decimal($params, 'min_stock', 12, 3) : '0';
        $this->checkCodes($actor, $data);

        return $this->transaction(function () use ($actor, $data) {
            $auto = !isset($data['sku']);
            if ($auto) {
                $data['sku'] = bin2hex(random_bytes(16));
            }
            $id = $this->insert('products', $data + ['shop_id' => $actor['shop_id'], 'created_by' => $actor['id']]);
            if ($auto) {
                $this->updateById('products', $id, ['sku' => sprintf('P%06d', $id)]);
            }
            $this->addPriceHistory($actor, $id, null, $data);
            return $id;
        });
    }

    public function update(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->checkCostAccess($actor, $params);
        $data = $this->only($params, ['name', 'sku', 'barcode', 'description']);
        foreach (['name', 'sku'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $this->invalid("Le champ $field ne peut pas être vide");
            }
        }
        foreach (['selling_price' => [11, 4], 'purchase_price' => [11, 4], 'min_stock' => [12, 3]] as $field => [$integers, $decimals]) {
            if (array_key_exists($field, $params)) {
                $data[$field] = $this->decimal($params, $field, $integers, $decimals);
            }
        }
        if (array_key_exists('category_id', $params)) {
            $data['category_id'] = $this->categoryId($actor, $params);
        }

        $this->transaction(function () use ($actor, $params, $id, $data) {
            // Ligne verrouillée : l'ancien prix historisé est bien celui qui est remplacé
            $product = $this->find($actor, $id, true);
            $this->checkCodes($actor, $data, $id);

            if (isset($params['base_unit_id'])) {
                $unitId = $this->requiredId($params, 'base_unit_id');
                if ($unitId !== (int) $product['base_unit_id']) {
                    (new Unit())->checkActive($unitId);
                    $this->checkUnitChange($id);
                }
                $data['base_unit_id'] = $unitId;
            }
            $this->updateById('products', $id, $data);

            $prices = array_intersect_key($data, ['selling_price' => 1, 'purchase_price' => 1]) + $product;
            if (
                (float) $prices['selling_price'] !== (float) $product['selling_price']
                || (float) $prices['purchase_price'] !== (float) $product['purchase_price']
            ) {
                $this->addPriceHistory($actor, $id, $product, $prices);
            }
        });
    }

    /** Enregistre la photo ($file vient de $_FILES) ou la retire si $file est null. Retourne son chemin */
    public function setImage(array $actor, array $params, ?array $file): ?string
    {
        $id = $this->requiredId($params);
        $this->find($actor, $id);
        $image = $file === null ? null : Image::save($file, "products/{$actor['shop_id']}");
        try {
            $old = $this->transaction(function () use ($actor, $id, $image) {
                $old = $this->find($actor, $id, true)['image'];
                $this->updateById('products', $id, ['image' => $image]);
                return $old;
            });
        } catch (\Throwable $e) {
            Image::delete($image);
            throw $e;
        }
        Image::delete($old);
        return $image;
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $product = $this->find($actor, $this->requiredId($params));
        $this->updateById('products', (int) $product['id'], ['is_active' => (int) $active]);
    }

    /** Suppression logique : les ventes et achats passés gardent leur produit */
    public function delete(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $this->find($actor, $id, true);
            if ($this->one("SELECT id FROM stock_balances WHERE product_id = :id AND quantity <> 0 LIMIT 1 FOR UPDATE", ['id' => $id])) {
                $this->conflict("Ce produit a encore du stock");
            }
            $purchase = $this->one(
                "SELECT p.reference FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
                 WHERE i.product_id = :id AND p.status IN ('draft', 'pending') LIMIT 1",
                ['id' => $id]
            );
            if ($purchase) {
                $this->conflict("Ce produit est attendu dans l'achat {$purchase['reference']}");
            }
            $this->run("UPDATE products SET deleted_at = NOW() WHERE id = :id", ['id' => $id]);
        });
    }

    public function restore(array $actor, array $params): void
    {
        $stmt = $this->run(
            "UPDATE products SET deleted_at = NULL WHERE id = :id AND shop_id = :shop_id AND deleted_at IS NOT NULL",
            ['id' => $this->requiredId($params), 'shop_id' => $actor['shop_id']]
        );
        if ($stmt->rowCount() === 0) {
            $this->notFound("Aucun produit supprimé avec cet identifiant");
        }
    }

    public function find(array $actor, int $id, bool $lock = false): array
    {
        $bind = ['id' => $id, 'shop_id' => $actor['shop_id']];
        // Une vente faite hors connexion peut concerner un produit supprimé depuis ; Sale le signale
        $visible = Offline::current() ? "" : " AND p.deleted_at IS NULL";
        // Dans une transaction, seule la lecture verrouillante donne les valeurs actuelles
        $locked = $lock ? $this->one("SELECT * FROM products p WHERE p.id = :id AND p.shop_id = :shop_id$visible FOR UPDATE", $bind) : [];
        if ($locked === null) {
            $this->notFound("Produit introuvable");
        }
        $product = $this->one(self::SELECT . " WHERE p.id = :id AND p.shop_id = :shop_id$visible", $bind);
        return $product ? array_merge($product, $locked) : $this->notFound("Produit introuvable");
    }

    /**
     * Coût moyen pondéré : à appeler avant l'entrée en stock, dans la même transaction.
     * Sans stock ou sans prix d'achat connu, le nouveau coût s'applique directement.
     */
    public function applyPurchaseCost(array $actor, int $id, string $quantity, string $cost): void
    {
        $product = $this->find($actor, $id, true);
        $stock = $this->one(
            "SELECT quantity FROM stock_balances WHERE shop_id = :shop_id AND product_id = :id FOR UPDATE",
            ['shop_id' => $actor['shop_id'], 'id' => $id]
        )['quantity'] ?? '0';

        if ((float) $stock > 0 && (float) $product['purchase_price'] > 0) {
            $cost = $this->one(
                "SELECT ROUND((CAST(:stock AS DECIMAL(15,3)) * CAST(:old AS DECIMAL(15,4)) + CAST(:quantity AS DECIMAL(15,3)) * CAST(:cost AS DECIMAL(15,4)))
                              / (CAST(:stock AS DECIMAL(15,3)) + CAST(:quantity AS DECIMAL(15,3))), 4) AS average",
                ['stock' => $stock, 'old' => $product['purchase_price'], 'quantity' => $quantity, 'cost' => $cost]
            )['average'];
        }
        if ((float) $cost === (float) $product['purchase_price']) {
            return;
        }
        $this->updateById('products', $id, ['purchase_price' => $cost]);
        $this->run(
            "UPDATE product_units SET purchase_price = ROUND(CAST(:cost AS DECIMAL(15,4)) * conversion_factor, 4) WHERE product_id = :id",
            ['cost' => $cost, 'id' => $id]
        );
        $this->addPriceHistory($actor, $id, $product, ['purchase_price' => $cost, 'selling_price' => $product['selling_price']]);
    }

    /** Un code-barres ne désigne qu'un produit ou qu'un conditionnement dans la boutique */
    public function checkBarcode(array $actor, string $barcode, int $exceptProductId = 0, int $exceptUnitId = 0): void
    {
        $used = $this->one(
            "SELECT id, name, deleted_at FROM products WHERE shop_id = :shop_id AND barcode = :barcode AND id <> :product_id
             UNION ALL
             SELECT p.id, p.name, p.deleted_at FROM product_units pu JOIN products p ON p.id = pu.product_id
             WHERE p.shop_id = :shop_id AND pu.barcode = :barcode AND pu.id <> :unit_id
             LIMIT 1",
            ['shop_id' => $actor['shop_id'], 'barcode' => $barcode, 'product_id' => $exceptProductId, 'unit_id' => $exceptUnitId]
        );
        $this->rejectUsed($used, "Ce code-barres");
    }

    private function checkCodes(array $actor, array $data, int $exceptId = 0): void
    {
        if (isset($data['sku'])) {
            $used = $this->one(
                "SELECT id, name, deleted_at FROM products WHERE shop_id = :shop_id AND sku = :sku AND id <> :id",
                ['shop_id' => $actor['shop_id'], 'sku' => $data['sku'], 'id' => $exceptId]
            );
            $this->rejectUsed($used, "Ce sku");
        }
        if (isset($data['barcode'])) {
            $this->checkBarcode($actor, (string) $data['barcode'], $exceptId);
        }
    }

    private function rejectUsed(?array $used, string $what): void
    {
        if ($used) {
            $state = $used['deleted_at'] !== null ? ", supprimé mais restaurable" : "";
            $this->conflict("$what est déjà utilisé par {$used['name']} (ID: {$used['id']}$state)");
        }
    }

    private function categoryId(array $actor, array $params): ?int
    {
        if (($params['category_id'] ?? '') === '') {
            return null;
        }
        return (int) (new Category())->find($actor, $this->requiredId($params, 'category_id'))['id'];
    }

    /** Les quantités et conversions existantes sont exprimées dans l'unité de base */
    private function checkUnitChange(int $id): void
    {
        foreach (['product_units', 'stock_movements', 'stock_balances', 'stock_count_items', 'sale_items', 'purchase_items'] as $table) {
            if ($this->one("SELECT id FROM $table WHERE product_id = :id LIMIT 1", ['id' => $id])) {
                $this->conflict("L'unité de base ne peut plus changer : le produit est déjà utilisé ($table)");
            }
        }
    }

    private function addPriceHistory(array $actor, int $id, ?array $old, array $new): void
    {
        $this->insert('product_price_histories', [
            'product_id' => $id,
            'old_purchase_price' => $old['purchase_price'] ?? null,
            'new_purchase_price' => $new['purchase_price'],
            'old_selling_price' => $old['selling_price'] ?? null,
            'new_selling_price' => $new['selling_price'],
            'changed_by' => $actor['id']
        ]);
    }

    private function withUnits(array $actor, array $product): array
    {
        $units = (new ProductUnit())->getByProduct((int) $product['id']);
        return $this->hideCosts($actor, [$product])[0] + ['units' => $this->hideCosts($actor, $units)];
    }
}
