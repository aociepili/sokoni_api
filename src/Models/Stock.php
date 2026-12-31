<?php

namespace App\Models;

/**
 * Soldes (stock_balances) et mouvements (stock_movements), toujours modifiés ensemble par move().
 * Les quantités sont dans l'unité de base du produit.
 */
class Stock extends Model
{
    private const ENTREES = ['purchase', 'sale_return', 'adjustment_in'];
    private const SORTIES = ['sale', 'purchase_return', 'damage', 'loss', 'adjustment_out'];
    private const MANUELS = ['adjustment_in', 'adjustment_out', 'damage', 'loss'];

    private const SELECT = "SELECT p.id AS product_id, p.name, p.sku, p.barcode, p.category_id, p.is_active, p.min_stock,
                                   u.abbreviation AS unit, COALESCE(b.quantity, 0) AS quantity,
                                   COALESCE(b.reserved_quantity, 0) AS reserved_quantity,
                                   COALESCE(b.quantity, 0) <= p.min_stock AS is_low
                            FROM products p
                            JOIN units u ON u.id = p.base_unit_id
                            LEFT JOIN stock_balances b ON b.product_id = p.id AND b.shop_id = p.shop_id";

    /** Filtres facultatifs : search, category_id, low (stock minimum atteint), negative (écarts à régulariser), page, limit */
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
        if (isset($params['low']) && $this->bool($params, 'low')) {
            $where .= " AND COALESCE(b.quantity, 0) <= p.min_stock";
        }
        if (isset($params['negative']) && $this->bool($params, 'negative')) {
            $where .= " AND b.quantity < 0";
        }
        return $this->paginate(self::SELECT . " WHERE $where", "p.name, p.id", $bind, $params);
    }

    public function getByProduct(array $actor, array $params): array
    {
        $product = (new Product())->find($actor, $this->requiredId($params, 'product_id'));
        return $this->one(self::SELECT . " WHERE p.id = :id", ['id' => $product['id']]);
    }

    /** Filtres facultatifs : product_id, type, date_from, date_to (AAAA-MM-JJ), page, limit */
    public function getMovements(array $actor, array $params): array
    {
        $where = "m.shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];

        if (isset($params['product_id'])) {
            $where .= " AND m.product_id = :product_id";
            $bind['product_id'] = $this->requiredId($params, 'product_id');
        }
        if (isset($params['type'])) {
            if (!in_array($params['type'], [...self::ENTREES, ...self::SORTIES], true)) {
                $this->invalid("Type de mouvement inconnu");
            }
            $where .= " AND m.movement_type = :type";
            $bind['type'] = $params['type'];
        }
        [$dates, $dateBind] = $this->period($params, 'm.created_at');
        $where .= $dates;
        $bind += $dateBind;

        $result = $this->paginate(
            "SELECT m.*, p.name AS product_name, u.name AS created_by_name FROM stock_movements m
             JOIN products p ON p.id = m.product_id JOIN users u ON u.id = m.created_by WHERE $where",
            "m.id DESC",
            $bind,
            $params
        );
        $result['data'] = $this->hideCosts($actor, $result['data']);
        return $result;
    }

    /** Ajustement manuel : adjustment_in, adjustment_out, damage ou loss */
    public function adjust(array $actor, array $params): array
    {
        $data = $this->required($params, ['type', 'reason']);
        if (!in_array($data['type'], self::MANUELS, true)) {
            $this->invalid("Le champ type doit être : " . implode(', ', self::MANUELS));
        }
        $productId = $this->requiredId($params, 'product_id');
        $quantity = $this->decimal($params, 'quantity', 12, 3);
        $unitId = isset($params['product_unit_id']) ? $this->requiredId($params, 'product_unit_id') : null;

        return $this->transaction(function () use ($actor, $productId, $data, $quantity, $unitId) {
            $base = $this->toBase($actor, $productId, $quantity, $unitId)['base_quantity'];
            $balance = $this->move($actor, $productId, $data['type'], $base, ['reason' => $data['reason']]);
            return ['base_quantity' => $base, 'balance' => $balance];
        });
    }

    /**
     * Enregistre un mouvement et met à jour le solde. À appeler dans une transaction ;
     * avec plusieurs produits, les traiter par id croissant pour éviter les interblocages.
     *
     * @param array $options reference_type, reference_id, unit_cost (sinon prix d'achat du produit), reason.
     * Seule une vente déjà faite hors connexion peut mettre le solde sous 0 : il ressort avec stock/readAll?negative=1
     * @return string nouveau solde
     */
    public function move(array $actor, int $productId, string $type, string $quantity, array $options = []): string
    {
        $product = (new Product())->find($actor, $productId, true);
        if ((float) $quantity <= 0) {
            $this->invalid("La quantité doit être supérieure à 0");
        }
        $in = in_array($type, self::ENTREES, true) ? $quantity : '0';
        $out = in_array($type, self::SORTIES, true) ? $quantity : '0';
        $key = ['shop_id' => $actor['shop_id'], 'product_id' => $productId];

        // Calcul fait par la base, en décimal exact
        $this->run("INSERT IGNORE INTO stock_balances (shop_id, product_id) VALUES (:shop_id, :product_id)", $key);
        $this->run(
            "UPDATE stock_balances SET quantity = quantity + CAST(:qin AS DECIMAL(15,3)) - CAST(:qout AS DECIMAL(15,3))
             WHERE shop_id = :shop_id AND product_id = :product_id",
            $key + ['qin' => $in, 'qout' => $out]
        );
        $balance = $this->one(
            "SELECT quantity, quantity - reserved_quantity AS available FROM stock_balances
             WHERE shop_id = :shop_id AND product_id = :product_id FOR UPDATE",
            $key
        );
        if ($out !== '0' && (float) $balance['available'] < 0 && !$this->tolerate(
            'stock', "Stock insuffisant pour {$product['name']} : {$balance['quantity']}", ['product_id' => $productId, 'quantity' => $out], ['balance' => $balance['quantity']]
        )) {
            $this->conflict("Stock insuffisant pour {$product['name']}");
        }

        $this->insert('stock_movements', $key + [
            'movement_type' => $type,
            'reference_type' => $options['reference_type'] ?? null,
            'reference_id' => $options['reference_id'] ?? null,
            'quantity_in' => $in,
            'quantity_out' => $out,
            'balance_after' => $balance['quantity'],
            'unit_cost' => $options['unit_cost'] ?? $product['purchase_price'],
            'reason' => $options['reason'] ?? null,
            'created_by' => $actor['id']
        ]);
        return $balance['quantity'];
    }

    /** Convertit une quantité saisie dans un conditionnement (ou null : unité de base) en unités de base */
    public function toBase(array $actor, int $productId, string $quantity, ?int $productUnitId): array
    {
        (new Product())->find($actor, $productId, true);
        if ($productUnitId === null) {
            return ['conversion_factor' => '1', 'base_quantity' => $quantity];
        }
        $unit = $this->one(
            "SELECT conversion_factor, ROUND(CAST(:quantity AS DECIMAL(15,3)) * conversion_factor, 3) AS base_quantity
             FROM product_units WHERE id = :id AND product_id = :product_id",
            ['quantity' => $quantity, 'id' => $productUnitId, 'product_id' => $productId]
        );
        return $unit ?? $this->notFound("Ce conditionnement n'appartient pas au produit");
    }
}
