<?php

namespace App\Models;

/**
 * Retour de marchandises au fournisseur, validé dès sa création : le stock sort et la dette diminue.
 * Le coût moyen des produits ne change pas.
 */
class PurchaseReturn extends DocumentReturn
{
    protected const TYPE = 'purchase';

    private const SELECT = "SELECT r.*, p.reference AS purchase_reference, s.name AS supplier_name, c.code AS currency FROM purchase_returns r
                            JOIN purchases p ON p.id = r.purchase_id JOIN suppliers s ON s.id = r.supplier_id
                            JOIN currencies c ON c.id = p.currency_id WHERE r.shop_id = :shop_id";

    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        if (isset($params['supplier_id'])) {
            $sql .= " AND r.supplier_id = :supplier_id";
            $bind['supplier_id'] = $this->requiredId($params, 'supplier_id');
        }
        return $this->paginate($sql, "r.id DESC", $bind, $params);
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $return = $this->one(self::SELECT . " AND r.id = :id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$return) {
            $this->notFound("Retour introuvable");
        }
        return $return + ['items' => $this->all(
            "SELECT i.*, p.name AS product_name, p.sku FROM purchase_return_items i JOIN products p ON p.id = i.product_id
             WHERE i.purchase_return_id = :id ORDER BY i.id",
            ['id' => $id]
        )];
    }

    /** items : [{purchase_item_id, quantity}], quantité dans l'unité de la ligne d'achat */
    public function create(array $actor, array $params): int
    {
        $purchaseId = $this->requiredId($params, 'purchase_id');
        $data = $this->required($params, ['reason']);
        $data['return_date'] = isset($params['return_date']) ? $this->date($params, 'return_date') : $this->today();
        $quantities = $this->quantities($params);

        return $this->transaction(function () use ($actor, $purchaseId, $data, $quantities) {
            // Ce verrou met en file les retours d'un même achat
            $purchase = (new Purchase())->lock($actor, $purchaseId);
            if ($purchase['received_at'] === null) {
                $this->conflict("Cet achat n'a pas été reçu");
            }
            $lines = $this->lines($purchaseId, $quantities);
            $id = $this->insert('purchase_returns', $data + [
                'shop_id' => $actor['shop_id'],
                'purchase_id' => $purchaseId,
                'supplier_id' => $purchase['supplier_id'],
                'reference' => (new Sequence())->next((int) $actor['shop_id'], 'RAC'),
                'status' => 'validated',
                'created_by' => $actor['id']
            ]);
            foreach ($lines as $line) {
                $this->returnLine($actor, $id, $line, $quantities[$line['id']]['quantity']);
            }

            $total = $this->total($id, $purchaseId);
            $this->updateById('purchase_returns', $id, ['total_amount' => $total]);
            (new Supplier())->updateAccount($purchaseId, '0', $total);
            return $id;
        });
    }

    private function returnLine(array $actor, int $returnId, array $line, string $quantity): void
    {
        $row = $this->amounts((int) $line['id'], $quantity);
        (new Stock())->move($actor, (int) $line['product_id'], 'purchase_return', $row['base_quantity'], [
            'reference_type' => 'purchase_return',
            'reference_id' => $returnId
        ]);
        $this->insert('purchase_return_items', [
            'purchase_return_id' => $returnId,
            'purchase_item_id' => $line['id'],
            'product_id' => $line['product_id'],
            'quantity' => $quantity,
            'unit_cost' => $row['unit'],
            'total' => $row['total']
        ]);
    }
}
