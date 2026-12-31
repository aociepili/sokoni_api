<?php

namespace App\Models;

/**
 * Inventaire : draft -> in_progress (premier comptage) -> validated, ou cancelled.
 * Le stock théorique est relevé au moment où un produit est compté. La validation applique
 * l'écart au stock du moment : les ventes faites entre-temps restent donc prises en compte.
 */
class StockCount extends Model
{
    private const OUVERT = ['draft', 'in_progress'];

    public function getAll(array $actor, array $params): array
    {
        $where = "s.shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];
        $status = $this->only($params, ['status'])['status'] ?? null;
        if ($status !== null) {
            $where .= " AND s.status = :status";
            $bind['status'] = $status;
        }
        return $this->paginate(
            "SELECT s.*, u.name AS created_by_name FROM stock_counts s JOIN users u ON u.id = s.created_by WHERE $where",
            "s.id DESC",
            $bind,
            $params
        );
    }

    public function getById(array $actor, array $params): array
    {
        $count = $this->find($actor, $this->requiredId($params));
        return $count + ['items' => $this->all(
            "SELECT i.*, p.name AS product_name, p.sku, u.abbreviation AS unit FROM stock_count_items i
             JOIN products p ON p.id = i.product_id JOIN units u ON u.id = p.base_unit_id
             WHERE i.stock_count_id = :id ORDER BY p.name",
            ['id' => $count['id']]
        )];
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->only($params, ['notes']);
        $data['count_date'] = isset($params['count_date']) ? $this->date($params, 'count_date') : $this->today();

        return $this->transaction(fn() => $this->insert('stock_counts', $data + [
            'shop_id' => $actor['shop_id'],
            'reference' => (new Sequence())->next((int) $actor['shop_id'], 'INV'),
            'created_by' => $actor['id']
        ]));
    }

    /** items : [{product_id, physical_quantity, reason}] ; recompter un produit remplace sa ligne */
    public function saveItems(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $items = $params['items'] ?? null;
        if (!is_array($items) || !$items) {
            $this->invalid("Le champ items est obligatoire (product_id, physical_quantity)");
        }

        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->invalid("Le champ items est invalide");
            }
            $productId = $this->requiredId($item, 'product_id');
            if (isset($rows[$productId])) {
                $this->invalid("Le produit $productId est présent deux fois");
            }
            $rows[$productId] = [
                'physical' => $this->decimal($item, 'physical_quantity', 12, 3),
                'reason' => $this->only($item, ['reason'])['reason'] ?? null
            ];
        }
        ksort($rows);

        $this->transaction(function () use ($actor, $id, $rows) {
            $this->find($actor, $id, true);
            foreach ($rows as $productId => $row) {
                $product = (new Product())->find($actor, $productId, true);
                $this->checkNotCountedElsewhere($id, $product);
                $this->saveItem((int) $actor['shop_id'], $id, $productId, $row);
            }
            $this->updateById('stock_counts', $id, ['status' => 'in_progress']);
        });
    }

    public function removeItem(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $productId = $this->requiredId($params, 'product_id');
        $this->transaction(function () use ($actor, $id, $productId) {
            $this->find($actor, $id, true);
            $stmt = $this->run(
                "DELETE FROM stock_count_items WHERE stock_count_id = :id AND product_id = :product_id",
                ['id' => $id, 'product_id' => $productId]
            );
            if ($stmt->rowCount() === 0) {
                $this->notFound("Ce produit n'est pas dans l'inventaire");
            }
        });
    }

    /** Applique les écarts au stock. Les produits non comptés ne changent pas */
    public function validate(array $actor, array $params): int
    {
        $id = $this->requiredId($params);
        return $this->transaction(function () use ($actor, $id) {
            $count = $this->find($actor, $id, true);
            $items = $this->all("SELECT * FROM stock_count_items WHERE stock_count_id = :id ORDER BY product_id FOR UPDATE", ['id' => $id]);
            if (!$items) {
                $this->conflict("Aucun produit n'a été compté");
            }

            $adjusted = 0;
            foreach ($items as $item) {
                if ((float) $item['difference'] === 0.0) {
                    continue;
                }
                (new Stock())->move(
                    $actor,
                    (int) $item['product_id'],
                    $item['difference'][0] === '-' ? 'adjustment_out' : 'adjustment_in',
                    ltrim($item['difference'], '-'),
                    [
                        'reference_type' => 'stock_count',
                        'reference_id' => $id,
                        'reason' => $item['reason'] ?? "Inventaire {$count['reference']}"
                    ]
                );
                $adjusted++;
            }
            $this->run(
                "UPDATE stock_counts SET status = 'validated', validated_by = :user_id, validated_at = NOW() WHERE id = :id",
                ['user_id' => $actor['id'], 'id' => $id]
            );
            return $adjusted;
        });
    }

    public function cancel(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $this->find($actor, $id, true);
            $this->updateById('stock_counts', $id, ['status' => 'cancelled']);
        });
    }

    /** $open : verrouille l'inventaire et exige qu'il soit encore modifiable */
    private function find(array $actor, int $id, bool $open = false): array
    {
        $count = $this->one(
            "SELECT * FROM stock_counts WHERE id = :id AND shop_id = :shop_id" . ($open ? " FOR UPDATE" : ""),
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        if (!$count) {
            $this->notFound("Inventaire introuvable");
        }
        if ($open && !in_array($count['status'], self::OUVERT, true)) {
            $this->conflict("Cet inventaire est déjà validé ou annulé");
        }
        return $count;
    }

    /** Sinon le même écart serait appliqué deux fois */
    private function checkNotCountedElsewhere(int $id, array $product): void
    {
        $other = $this->one(
            "SELECT s.reference FROM stock_count_items i JOIN stock_counts s ON s.id = i.stock_count_id
             WHERE i.product_id = :product_id AND s.id <> :id AND s.status IN ('draft', 'in_progress') LIMIT 1 LOCK IN SHARE MODE",
            ['product_id' => $product['id'], 'id' => $id]
        );
        if ($other) {
            $this->conflict("{$product['name']} est déjà compté dans l'inventaire {$other['reference']}, encore ouvert");
        }
    }

    private function saveItem(int $shopId, int $id, int $productId, array $row): void
    {
        $balance = $this->one(
            "SELECT quantity FROM stock_balances WHERE shop_id = :shop_id AND product_id = :product_id FOR UPDATE",
            ['shop_id' => $shopId, 'product_id' => $productId]
        );
        $this->run(
            "INSERT INTO stock_count_items (stock_count_id, product_id, theoretical_quantity, physical_quantity, difference, reason)
             VALUES (:id, :product_id, :theoretical, :physical, CAST(:physical AS DECIMAL(15,3)) - CAST(:theoretical AS DECIMAL(15,3)), :reason)
             ON DUPLICATE KEY UPDATE theoretical_quantity = VALUES(theoretical_quantity), physical_quantity = VALUES(physical_quantity),
                                     difference = VALUES(difference), reason = VALUES(reason)",
            ['id' => $id, 'product_id' => $productId, 'theoretical' => $balance['quantity'] ?? '0'] + $row
        );
    }
}
