<?php

namespace App\Models;

use App\Core\Offline;

/**
 * Vente, validée dès sa création : le stock sort, les paiements sont encaissés et le reste devient un crédit.
 * Les montants sont dans la devise de la vente. Elle ne se modifie pas : corriger avec un retour.
 * total_amount = subtotal - discount, plus tax_amount si la TVA n'est pas déjà comprise dans les prix (tax_included).
 * sale_items.unit_cost est le coût moyen d'une unité de base, dans la devise de référence.
 */
class Sale extends Model
{
    private const SELECT = "SELECT s.*, k.name AS customer_name, c.code AS currency, u.name AS created_by_name FROM sales s
                            LEFT JOIN customers k ON k.id = s.customer_id JOIN currencies c ON c.id = s.currency_id
                            JOIN users u ON u.id = s.created_by WHERE s.shop_id = :shop_id";

    /** Filtres facultatifs : search (référence), customer_id, payment_status, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        $filters = $this->only($params, ['search', 'payment_status']);
        if (isset($filters['search'])) {
            $sql .= " AND (s.reference LIKE :search OR s.local_operation_id LIKE :search)";
            $bind['search'] = $this->like($filters['search']);
        }
        if (isset($filters['payment_status'])) {
            $sql .= " AND s.payment_status = :payment_status";
            $bind['payment_status'] = $filters['payment_status'];
        }
        if (isset($params['customer_id'])) {
            $sql .= " AND s.customer_id = :customer_id";
            $bind['customer_id'] = $this->requiredId($params, 'customer_id');
        }
        [$dates, $dateBind] = $this->period($params, 's.sale_date');
        return $this->paginate($sql . $dates, "s.id DESC", $bind + $dateBind, $params);
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $sale = $this->one(self::SELECT . " AND s.id = :id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$sale) {
            $this->notFound("Vente introuvable");
        }
        $items = $this->all(
            "SELECT i.*, COALESCE(pu.abbreviation, bu.abbreviation) AS unit,
                    COALESCE((SELECT SUM(ri.quantity) FROM sale_return_items ri WHERE ri.sale_item_id = i.id), 0) AS returned_quantity
             FROM sale_items i JOIN products pr ON pr.id = i.product_id JOIN units bu ON bu.id = pr.base_unit_id
             LEFT JOIN product_units x ON x.id = i.product_unit_id LEFT JOIN units pu ON pu.id = x.unit_id
             WHERE i.sale_id = :id ORDER BY i.id",
            ['id' => $id]
        );
        return $sale + [
            'items' => $this->hideCosts($actor, $items),
            'payments' => (new Payment())->withChanges($this->all(
                "SELECT p.id, p.reference, p.transaction_type, p.amount, p.change_gap, c.code AS currency, m.name AS method_name, p.payment_date, p.status, a.allocated_amount
                 FROM payment_allocations a JOIN payments p ON p.id = a.payment_id JOIN currencies c ON c.id = p.currency_id
                 JOIN payment_methods m ON m.id = p.payment_method_id
                 WHERE (a.document_type = 'sale' AND a.document_id = :id)
                    OR (a.document_type = 'customer_credit' AND a.document_id = (SELECT id FROM customer_credits WHERE sale_id = :id))
                 ORDER BY p.id",
                ['id' => $id]
            )),
            'credit' => $this->one("SELECT * FROM customer_credits WHERE sale_id = :id", ['id' => $id]),
            'returns' => $this->all("SELECT id, reference, return_date, total_amount, tax_amount, refund_amount, reason FROM sale_returns WHERE sale_id = :id ORDER BY id", ['id' => $id])
        ];
    }

    /**
     * items : [{product_id, quantity, product_unit_id, unit_price, discount}] ; sans unit_price, prix du catalogue.
     * payments : [{payment_method_id, amount, currency_id, transaction_reference, change}] ; le reste exige un client.
     * change : [{currency_id, amount}], monnaie rendue ; amount est alors la somme remise par le client.
     * with_tax : vente avec TVA, au taux de la boutique (sans TVA par défaut).
     * local_operation_id (UUID, facultatif) : renvoyer la même vente ne la crée pas deux fois.
     */
    public function create(array $actor, array $params): array
    {
        $localId = $this->uuid($params, 'local_operation_id');
        if ($localId !== null) {
            $existing = $this->one("SELECT id FROM sales WHERE shop_id = :shop_id AND local_operation_id = :local_id", ['shop_id' => $actor['shop_id'], 'local_id' => $localId]);
            if ($existing) {
                return $this->summary((int) $existing['id']);
            }
        }

        $items = $this->items($actor, $params);
        $payments = $params['payments'] ?? [];
        if (!is_array($payments) || array_filter($payments, fn($payment) => !is_array($payment))) {
            $this->invalid("Le champ payments est invalide");
        }
        $discount = isset($params['discount']) ? $this->decimal($params, 'discount', 13, 2) : '0';
        if ((float) $discount > 0) {
            $this->checkDiscount($actor, "Remise de $discount", ['discount' => $discount]);
        }
        $customerId = isset($params['customer_id']) ? $this->requiredId($params, 'customer_id') : null;
        $dueDate = isset($params['due_date']) ? $this->date($params, 'due_date') : null;
        $currencyId = isset($params['currency_id']) ? $this->requiredId($params, 'currency_id') : $this->shopCurrencyId($actor);
        $sale = [
            'currency_id' => $currencyId,
            'exchange_rate' => (new ExchangeRate())->getRate((int) $actor['shop_id'], $currencyId)
        ] + $this->tax($actor, $params);
        $notes = $this->only($params, ['notes']);

        $id = $this->transaction(function () use ($actor, $localId, $items, $payments, $discount, $customerId, $dueDate, $sale, $notes) {
            $customer = $customerId !== null ? (new Customer())->lock($actor, $customerId) : null;
            if ($customer && !$customer['is_active'] && !$this->tolerate('inactive', "Le client {$customer['name']} est désactivé", ['customer_id' => $customerId])) {
                $this->conflict("Ce client est désactivé");
            }
            $reference = (new Sequence())->next((int) $actor['shop_id'], 'VTE');
            $id = $this->insert('sales', $sale + $notes + [
                'shop_id' => $actor['shop_id'],
                'customer_id' => $customerId,
                'reference' => $reference,
                'sale_date' => $this->now(),
                'discount' => $discount,
                'status' => 'validated',
                'created_by' => $actor['id'],
                'validated_by' => $actor['id'],
                'device_id' => Offline::current()?->deviceId,
                'local_operation_id' => $localId
            ]);
            foreach ($items as $item) {
                $this->sellItem($actor, $id, $item, $sale['exchange_rate']);
            }

            $due = $this->updateTotals($id);
            foreach ($payments as $payment) {
                $allocated = (new Payment())->settle($actor, 'receipt', $payment, 'sale', $id, $sale, $due, "Vente $reference")['allocated'];
                $due = $this->one("SELECT CAST(:due AS DECIMAL(15,2)) - CAST(:allocated AS DECIMAL(15,2)) AS due", ['due' => $due, 'allocated' => $allocated])['due'];
            }
            $this->run(
                "UPDATE sales SET due_amount = CAST(:due AS DECIMAL(15,2)), paid_amount = total_amount - CAST(:due AS DECIMAL(15,2)) WHERE id = :id",
                ['due' => $due, 'id' => $id]
            );
            $this->run(
                "UPDATE sales SET payment_status = CASE WHEN due_amount <= 0 THEN 'paid' WHEN paid_amount > 0 THEN 'partially_paid' ELSE 'unpaid' END WHERE id = :id",
                ['id' => $id]
            );
            if ((float) $due > 0) {
                if (!$customer) {
                    $this->invalid("Il reste $due à payer : choisissez un client pour vendre à crédit");
                }
                (new Customer())->openCredit($actor, $customer, $id, $due, $sale['exchange_rate'], $dueDate);
            }
            return $id;
        });
        return $this->summary($id);
    }

    /** Verrouille une vente de la boutique */
    public function lock(array $actor, int $id): array
    {
        $sale = $this->one("SELECT * FROM sales WHERE id = :id AND shop_id = :shop_id FOR UPDATE", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        return $sale ?? $this->notFound("Vente introuvable");
    }

    private function summary(int $id): array
    {
        $sale = $this->one("SELECT id, reference, tax_amount, total_amount, paid_amount, due_amount, payment_status FROM sales WHERE id = :id", ['id' => $id]);
        return $sale + ['change' => $this->all(
            "SELECT x.currency_id, c.code AS currency, SUM(x.amount) AS amount FROM payment_changes x
             JOIN payment_allocations a ON a.payment_id = x.payment_id AND a.document_type = 'sale' AND a.document_id = :id
             JOIN currencies c ON c.id = x.currency_id GROUP BY x.currency_id, c.code ORDER BY x.currency_id",
            ['id' => $id]
        )];
    }

    private function items(array $actor, array $params): array
    {
        $items = $params['items'] ?? null;
        if (!is_array($items) || !$items) {
            $this->invalid("Le champ items est obligatoire (product_id, quantity)");
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->invalid("Le champ items est invalide");
            }
            $row = [
                'product_id' => $this->requiredId($item, 'product_id'),
                'product_unit_id' => isset($item['product_unit_id']) ? $this->requiredId($item, 'product_unit_id') : null,
                'quantity' => $this->decimal($item, 'quantity', 12, 3),
                'unit_price' => isset($item['unit_price']) ? $this->decimal($item, 'unit_price', 11, 4) : null,
                'discount' => isset($item['discount']) ? $this->decimal($item, 'discount', 13, 2) : '0'
            ];
            if ((float) $row['discount'] > 0) {
                $this->checkDiscount($actor, "Remise de {$row['discount']} sur une ligne", ['product_id' => $row['product_id'], 'discount' => $row['discount']]);
            }
            if ($row['unit_price'] === null && Offline::current()) {
                $this->invalid("Le champ unit_price est obligatoire pour une vente faite hors connexion");
            }
            $rows[] = $row;
        }
        usort($rows, fn($a, $b) => $a['product_id'] <=> $b['product_id']);
        return $rows;
    }

    private function sellItem(array $actor, int $saleId, array $item, string $rate): void
    {
        $product = (new Product())->find($actor, $item['product_id'], true);
        if ((!$product['is_active'] || $product['deleted_at'] !== null)
            && !$this->tolerate('inactive', "{$product['name']} est désactivé ou supprimé", ['product_id' => $product['id']])
        ) {
            $this->conflict("{$product['name']} est désactivé");
        }
        $base = (new Stock())->toBase($actor, $item['product_id'], $item['quantity'], $item['product_unit_id']);

        $price = $this->catalogPrice($product, $item['product_unit_id'], $rate);
        if ($item['unit_price'] !== null && (float) $item['unit_price'] !== (float) $price) {
            if (!$this->can($actor, 'sale.discount') && !$this->tolerate(
                'price', "{$product['name']} vendu à " . (float) $item['unit_price'] . " au lieu de " . (float) $price,
                ['product_id' => $product['id'], 'unit_price' => $item['unit_price']], ['unit_price' => $price]
            )) {
                $this->checkPermission($actor, 'sale.discount');
            }
            $price = $item['unit_price'];
        }
        $item['unit_price'] = $price;

        (new Stock())->move($actor, $item['product_id'], 'sale', $base['base_quantity'], [
            'reference_type' => 'sale',
            'reference_id' => $saleId
        ]);
        $this->insert('sale_items', $item + $base + [
            'sale_id' => $saleId,
            'product_name' => $product['name'],
            'unit_cost' => $product['purchase_price'],
            'total' => $this->lineTotal($item['quantity'], $price, $item['discount'])
        ]);
    }

    /** Prix du catalogue converti dans la devise de la vente */
    private function catalogPrice(array $product, ?int $productUnitId, string $rate): string
    {
        $price = $productUnitId === null
            ? $product['selling_price']
            : $this->one("SELECT selling_price FROM product_units WHERE id = :id", ['id' => $productUnitId])['selling_price'];
        return $this->one("SELECT ROUND(CAST(:price AS DECIMAL(15,4)) / CAST(:rate AS DECIMAL(20,10)), 4) AS price", ['price' => $price, 'rate' => $rate])['price'];
    }

    private function checkDiscount(array $actor, string $message, array $local): void
    {
        if (!$this->can($actor, 'sale.discount') && !$this->tolerate('discount', "$message, sans la permission", $local)) {
            $this->checkPermission($actor, 'sale.discount');
        }
    }

    /** Réglages de TVA de la boutique, copiés sur la vente ; hors connexion, ceux que l'appareil a appliqués */
    private function tax(array $actor, array $params): array
    {
        if (!isset($params['with_tax']) || !$this->bool($params, 'with_tax')) {
            return [];
        }
        $shop = $this->one("SELECT tax_rate, prices_include_tax AS tax_included FROM shops WHERE id = :id", ['id' => $actor['shop_id']]);
        if (Offline::current() && isset($params['tax_rate'])) {
            $used = [
                'tax_rate' => $this->decimal($params, 'tax_rate', 2, 2),
                'tax_included' => isset($params['tax_included']) ? $this->bool($params, 'tax_included') : 0
            ];
            if ((float) $used['tax_rate'] !== (float) $shop['tax_rate'] || (int) $used['tax_included'] !== (int) $shop['tax_included']) {
                $this->tolerate('tax', "TVA appliquée avec d'anciens réglages", $used, $shop);
            }
            return $used;
        }
        if ((float) $shop['tax_rate'] <= 0) {
            $this->conflict("Renseignez d'abord le taux de TVA de la boutique");
        }
        return $shop;
    }

    private function updateTotals(int $id): string
    {
        $subtotal = $this->one("SELECT SUM(total) AS subtotal FROM sale_items WHERE sale_id = :id", ['id' => $id])['subtotal'];
        $this->updateById('sales', $id, ['subtotal' => $subtotal]);
        $totals = $this->one(
            "SELECT subtotal - discount AS net,
                    ROUND((subtotal - discount) * tax_rate / (100 + IF(tax_included, tax_rate, 0)), 2) AS tax_amount,
                    subtotal - discount + IF(tax_included, 0, ROUND((subtotal - discount) * tax_rate / 100, 2)) AS total_amount
             FROM sales WHERE id = :id",
            ['id' => $id]
        );
        if ((float) $totals['net'] < 0) {
            $this->invalid("La remise dépasse le montant de la vente");
        }
        $this->updateById('sales', $id, ['tax_amount' => $totals['tax_amount'], 'total_amount' => $totals['total_amount']]);
        return $totals['total_amount'];
    }
}
