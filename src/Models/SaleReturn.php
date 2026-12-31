<?php

namespace App\Models;

/**
 * Retour client, validé dès sa création. Son montant réduit d'abord le crédit de la vente ;
 * ce que le client avait déjà payé lui est remboursé, dans la devise de la vente.
 */
class SaleReturn extends DocumentReturn
{
    protected const TYPE = 'sale';
    protected const NET = 'p.total_amount';

    private const SELECT = "SELECT r.*, s.reference AS sale_reference, k.name AS customer_name, c.code AS currency FROM sale_returns r
                            JOIN sales s ON s.id = r.sale_id JOIN currencies c ON c.id = s.currency_id
                            LEFT JOIN customers k ON k.id = r.customer_id WHERE r.shop_id = :shop_id";

    /** Filtres facultatifs : customer_id, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        if (isset($params['customer_id'])) {
            $sql .= " AND r.customer_id = :customer_id";
            $bind['customer_id'] = $this->requiredId($params, 'customer_id');
        }
        [$dates, $dateBind] = $this->period($params, 'r.return_date');
        return $this->paginate($sql . $dates, "r.id DESC", $bind + $dateBind, $params);
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $return = $this->one(self::SELECT . " AND r.id = :id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$return) {
            $this->notFound("Retour introuvable");
        }
        return $return + ['items' => $this->all(
            "SELECT i.*, x.product_name FROM sale_return_items i JOIN sale_items x ON x.id = i.sale_item_id WHERE i.sale_return_id = :id ORDER BY i.id",
            ['id' => $id]
        )];
    }

    /**
     * items : [{sale_item_id, quantity, is_restockable}] ; is_restockable = false : l'article abîmé ne revient pas en stock.
     * payment_method_id : obligatoire s'il y a de l'argent à rendre.
     */
    public function create(array $actor, array $params): int
    {
        $saleId = $this->requiredId($params, 'sale_id');
        $data = $this->required($params, ['reason']);
        $quantities = $this->quantities($params);

        return $this->transaction(function () use ($actor, $params, $saleId, $data, $quantities) {
            // Ce verrou met en file les retours d'une même vente
            $sale = (new Sale())->lock($actor, $saleId);
            $lines = $this->lines($saleId, $quantities);
            $reference = (new Sequence())->next((int) $actor['shop_id'], 'RVT');
            $id = $this->insert('sale_returns', $data + [
                'shop_id' => $actor['shop_id'],
                'sale_id' => $saleId,
                'customer_id' => $sale['customer_id'],
                'reference' => $reference,
                'return_date' => $this->now(),
                'status' => 'validated',
                'created_by' => $actor['id']
            ]);
            foreach ($lines as $line) {
                $this->returnLine($actor, $id, $line, $quantities[$line['id']]);
            }

            $total = $this->total($id, $saleId);
            $split = $this->one(
                "SELECT LEAST(CAST(:total AS DECIMAL(15,2)), due_amount) AS credit,
                        CAST(:total AS DECIMAL(15,2)) - LEAST(CAST(:total AS DECIMAL(15,2)), due_amount) AS refund
                 FROM sales WHERE id = :id",
                ['total' => $total, 'id' => $saleId]
            );
            if ((float) $split['credit'] > 0) {
                (new Customer())->updateCredit($saleId, '0', $split['credit']);
            }
            if ((float) $split['refund'] > 0) {
                $payment = ['amount' => $split['refund']] + $this->only($params, ['payment_method_id', 'transaction_reference']);
                (new Payment())->settle($actor, 'disbursement', $payment, 'sale', $saleId, $sale, $split['refund'], "Retour $reference");
            }
            // TVA calculée en cumulé : le retour complet redonne exactement celle de la vente
            $tax = $this->one(
                "SELECT IF(s.total_amount > 0, ROUND(s.tax_amount * (d.total + CAST(:total AS DECIMAL(15,2))) / s.total_amount, 2), 0) - d.tax AS tax
                 FROM sales s JOIN (SELECT COALESCE(SUM(total_amount), 0) AS total, COALESCE(SUM(tax_amount), 0) AS tax FROM sale_returns WHERE sale_id = :id) d
                 WHERE s.id = :id",
                ['total' => $total, 'id' => $saleId]
            )['tax'];
            $this->updateById('sale_returns', $id, ['total_amount' => $total, 'tax_amount' => $tax, 'refund_amount' => $split['refund']]);
            return $id;
        });
    }

    private function returnLine(array $actor, int $returnId, array $line, array $returned): void
    {
        $row = $this->amounts((int) $line['id'], $returned['quantity']);
        $restock = isset($returned['item']['is_restockable']) ? $this->bool($returned['item'], 'is_restockable') : 1;
        if ($restock) {
            (new Stock())->move($actor, (int) $line['product_id'], 'sale_return', $row['base_quantity'], [
                'reference_type' => 'sale_return',
                'reference_id' => $returnId,
                'unit_cost' => $line['unit_cost']
            ]);
        }
        $this->insert('sale_return_items', [
            'sale_return_id' => $returnId,
            'sale_item_id' => $line['id'],
            'product_id' => $line['product_id'],
            'quantity' => $returned['quantity'],
            'unit_price' => $row['unit'],
            'is_restockable' => $restock,
            'total' => $row['total']
        ]);
    }
}
