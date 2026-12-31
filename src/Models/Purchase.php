<?php

namespace App\Models;

/**
 * Achat : draft -> pending (commandé) -> received, puis partially_paid / paid selon les paiements.
 * Annulable avant la réception ; ensuite, il faut passer par un retour.
 * Les montants sont dans la devise de l'achat, et le total est :
 *   subtotal (somme des lignes) - discount + additional_costs
 */
class Purchase extends Model
{
    private const OUVERT = ['draft', 'pending'];
    private const SELECT = "SELECT p.*, s.name AS supplier_name, c.code AS currency, u.name AS created_by_name FROM purchases p
                            JOIN suppliers s ON s.id = p.supplier_id JOIN currencies c ON c.id = p.currency_id
                            JOIN users u ON u.id = p.created_by";

    /** Filtres facultatifs : search (référence, facture), supplier_id, status, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $where = "p.shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];
        $filters = $this->only($params, ['search', 'status']);
        if (isset($filters['search'])) {
            $where .= " AND (p.reference LIKE :search OR p.invoice_number LIKE :search)";
            $bind['search'] = $this->like($filters['search']);
        }
        if (isset($filters['status'])) {
            $where .= " AND p.status = :status";
            $bind['status'] = $filters['status'];
        }
        if (isset($params['supplier_id'])) {
            $where .= " AND p.supplier_id = :supplier_id";
            $bind['supplier_id'] = $this->requiredId($params, 'supplier_id');
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
            if (isset($params[$field])) {
                $where .= " AND p.purchase_date $operator :$field";
                $bind[$field] = $this->date($params, $field);
            }
        }
        return $this->paginate(self::SELECT . " WHERE $where", "p.id DESC", $bind, $params);
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $purchase = $this->one(self::SELECT . " WHERE p.id = :id AND p.shop_id = :shop_id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$purchase) {
            $this->notFound("Achat introuvable");
        }
        return $purchase + [
            'items' => $this->all(
                "SELECT i.*, pr.name AS product_name, pr.sku, COALESCE(pu.abbreviation, bu.abbreviation) AS unit,
                        COALESCE((SELECT SUM(ri.quantity) FROM purchase_return_items ri WHERE ri.purchase_item_id = i.id), 0) AS returned_quantity
                 FROM purchase_items i JOIN products pr ON pr.id = i.product_id JOIN units bu ON bu.id = pr.base_unit_id
                 LEFT JOIN product_units x ON x.id = i.product_unit_id LEFT JOIN units pu ON pu.id = x.unit_id
                 WHERE i.purchase_id = :id ORDER BY i.id",
                ['id' => $id]
            ),
            'account' => $this->one("SELECT * FROM supplier_accounts WHERE purchase_id = :id", ['id' => $id]),
            'returns' => $this->all("SELECT id, reference, return_date, total_amount, reason FROM purchase_returns WHERE purchase_id = :id ORDER BY id", ['id' => $id])
        ];
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->header($actor, $params, null);
        $items = $this->items($params);

        return $this->transaction(function () use ($actor, $data, $items) {
            $id = $this->insert('purchases', $data + [
                'shop_id' => $actor['shop_id'],
                'reference' => (new Sequence())->next((int) $actor['shop_id'], 'ACH'),
                'created_by' => $actor['id']
            ]);
            $this->saveItems($actor, $id, $items);
            $this->updateTotals($id);
            return $id;
        });
    }

    /** Avant la réception. Si items est envoyé, il remplace toutes les lignes */
    public function update(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $items = array_key_exists('items', $params) ? $this->items($params) : null;

        $this->transaction(function () use ($actor, $params, $id, $items) {
            $data = $this->header($actor, $params, $this->findOpen($actor, $id));
            if ($data) {
                $this->updateById('purchases', $id, $data);
            }
            if ($items !== null) {
                $this->run("DELETE FROM purchase_items WHERE purchase_id = :id", ['id' => $id]);
                $this->saveItems($actor, $id, $items);
            }
            $this->updateTotals($id);
        });
    }

    /** Marque l'achat comme commandé au fournisseur */
    public function order(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            if ($this->findOpen($actor, $id)['status'] !== 'draft') {
                $this->conflict("Cet achat est déjà commandé");
            }
            $this->updateById('purchases', $id, ['status' => 'pending']);
        });
    }

    public function cancel(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $this->findOpen($actor, $id);
            $this->updateById('purchases', $id, ['status' => 'cancelled']);
        });
    }

    /**
     * Réception complète : fixe le taux de change du jour, entre les produits en stock,
     * recalcule leur coût moyen et ouvre la dette fournisseur (due_date facultatif).
     */
    public function receive(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $dueDate = isset($params['due_date']) ? $this->date($params, 'due_date') : null;

        $this->transaction(function () use ($actor, $id, $dueDate) {
            $purchase = $this->findOpen($actor, $id);
            $rate = (new ExchangeRate())->getRate((int) $actor['shop_id'], (int) $purchase['currency_id']);
            $this->run(
                "UPDATE purchases SET status = 'received', received_at = NOW(), validated_by = :user_id, exchange_rate = :rate WHERE id = :id",
                ['user_id' => $actor['id'], 'rate' => $rate, 'id' => $id]
            );

            // Coût d'une unité de base, en devise de référence : la remise globale et les frais
            // sont répartis sur les lignes en proportion de leur montant
            $items = $this->all(
                "SELECT i.product_id, i.base_quantity,
                        IF(p.subtotal > 0, ROUND(i.total * p.total_amount * p.exchange_rate / (p.subtotal * i.base_quantity), 4), 0) AS base_cost
                 FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
                 WHERE p.id = :id ORDER BY i.product_id, i.id",
                ['id' => $id]
            );
            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                (new Product())->applyPurchaseCost($actor, $productId, $item['base_quantity'], $item['base_cost']);
                (new Stock())->move($actor, $productId, 'purchase', $item['base_quantity'], [
                    'reference_type' => 'purchase',
                    'reference_id' => $id,
                    'unit_cost' => $item['base_cost']
                ]);
            }

            $this->insert('supplier_accounts', [
                'supplier_id' => $purchase['supplier_id'],
                'purchase_id' => $id,
                'total_amount' => $purchase['total_amount'],
                'balance' => $purchase['total_amount'],
                'due_date' => $dueDate,
                'status' => (float) $purchase['total_amount'] > 0 ? 'pending' : 'paid'
            ]);
        });
    }

    /** Verrouille un achat de la boutique ; à appeler en premier dans une transaction */
    public function lock(array $actor, int $id): array
    {
        $purchase = $this->one(
            "SELECT * FROM purchases WHERE id = :id AND shop_id = :shop_id FOR UPDATE",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $purchase ?? $this->notFound("Achat introuvable");
    }

    private function findOpen(array $actor, int $id): array
    {
        $purchase = $this->lock($actor, $id);
        if (!in_array($purchase['status'], self::OUVERT, true)) {
            $this->conflict("Cet achat est déjà reçu ou annulé");
        }
        return $purchase;
    }

    /** Champs d'en-tête ; $current est null à la création */
    private function header(array $actor, array $params, ?array $current): array
    {
        $data = $this->only($params, ['invoice_number', 'notes']);
        foreach (['discount', 'additional_costs'] as $field) {
            if (isset($params[$field])) {
                $data[$field] = $this->decimal($params, $field, 13, 2);
            }
        }
        if ($current === null || isset($params['supplier_id'])) {
            $data['supplier_id'] = $this->requiredId($params, 'supplier_id');
            (new Supplier())->checkActive($actor, $data['supplier_id']);
        }
        if ($current === null || isset($params['purchase_date'])) {
            $data['purchase_date'] = isset($params['purchase_date']) ? $this->date($params, 'purchase_date') : $this->today();
        }
        if ($current === null || isset($params['currency_id'])) {
            $data['currency_id'] = isset($params['currency_id'])
                ? $this->requiredId($params, 'currency_id')
                : $this->shopCurrencyId($actor);
            // Taux provisoire : celui du jour de réception le remplacera
            $data['exchange_rate'] = (new ExchangeRate())->getRate((int) $actor['shop_id'], $data['currency_id']);
        }
        $this->checkInvoice($data + ($current ?? []));
        return $data;
    }

    /** Évite de saisir deux fois la même facture */
    private function checkInvoice(array $purchase): void
    {
        if (!isset($purchase['invoice_number'])) {
            return;
        }
        $other = $this->one(
            "SELECT reference FROM purchases WHERE supplier_id = :supplier_id AND invoice_number = :invoice AND status <> 'cancelled' AND id <> :id LIMIT 1",
            ['supplier_id' => $purchase['supplier_id'], 'invoice' => $purchase['invoice_number'], 'id' => $purchase['id'] ?? 0]
        );
        if ($other) {
            $this->conflict("Cette facture est déjà enregistrée dans l'achat {$other['reference']}");
        }
    }

    private function items(array $params): array
    {
        $items = $params['items'] ?? null;
        if (!is_array($items) || !$items) {
            $this->invalid("Le champ items est obligatoire (product_id, quantity, unit_cost)");
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->invalid("Le champ items est invalide");
            }
            $rows[] = [
                'product_id' => $this->requiredId($item, 'product_id'),
                'product_unit_id' => isset($item['product_unit_id']) ? $this->requiredId($item, 'product_unit_id') : null,
                'quantity' => $this->decimal($item, 'quantity', 12, 3),
                'unit_cost' => $this->decimal($item, 'unit_cost', 11, 4),
                'discount' => isset($item['discount']) ? $this->decimal($item, 'discount', 13, 2) : '0'
            ];
        }
        usort($rows, fn($a, $b) => $a['product_id'] <=> $b['product_id']);
        return $rows;
    }

    private function saveItems(array $actor, int $id, array $items): void
    {
        foreach ($items as $item) {
            $base = (new Stock())->toBase($actor, $item['product_id'], $item['quantity'], $item['product_unit_id']);
            if ((float) $base['base_quantity'] <= 0) {
                $this->invalid("La quantité doit être supérieure à 0");
            }
            $total = $this->lineTotal($item['quantity'], $item['unit_cost'], $item['discount']);
            $this->insert('purchase_items', $item + $base + ['purchase_id' => $id, 'total' => $total]);
        }
    }

    private function updateTotals(int $id): void
    {
        $sums = $this->one(
            "SELECT t.subtotal, p.additional_costs, t.subtotal - p.discount AS net, t.subtotal - p.discount + p.additional_costs AS total
             FROM purchases p JOIN (SELECT purchase_id, SUM(total) AS subtotal FROM purchase_items WHERE purchase_id = :id GROUP BY purchase_id) t
               ON t.purchase_id = p.id",
            ['id' => $id]
        );
        if ((float) $sums['net'] < 0) {
            $this->invalid("La remise dépasse le montant de l'achat");
        }
        if ((float) $sums['subtotal'] === 0.0 && (float) $sums['additional_costs'] > 0) {
            $this->invalid("Les frais ne peuvent pas être répartis sur des lignes à 0");
        }
        $this->updateById('purchases', $id, ['subtotal' => $sums['subtotal'], 'total_amount' => $sums['total']]);
    }
}
