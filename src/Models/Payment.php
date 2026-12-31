<?php

namespace App\Models;

/**
 * Encaissements (receipt) et décaissements (disbursement). Un paiement est dans sa propre devise ;
 * payment_allocations.allocated_amount est sa valeur dans la devise du document réglé.
 * payments.amount est la somme remise : montant net = amount - monnaie rendue (payment_changes).
 */
class Payment extends Model
{
    private const SELECT = "SELECT p.*, m.name AS method_name, m.type AS method_type, c.code AS currency, u.name AS received_by_name FROM payments p
                            JOIN payment_methods m ON m.id = p.payment_method_id JOIN currencies c ON c.id = p.currency_id
                            JOIN users u ON u.id = p.received_by WHERE p.shop_id = :shop_id";

    /** Filtres facultatifs : type, payment_method_id, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        $type = $this->only($params, ['type'])['type'] ?? null;
        if ($type !== null) {
            $sql .= " AND p.transaction_type = :type";
            $bind['type'] = $type;
        }
        if (isset($params['payment_method_id'])) {
            $sql .= " AND p.payment_method_id = :method_id";
            $bind['method_id'] = $this->requiredId($params, 'payment_method_id');
        }
        [$dates, $dateBind] = $this->period($params, 'p.payment_date');
        $page = $this->paginate($sql . $dates, "p.id DESC", $bind + $dateBind, $params);
        return array_replace($page, ['data' => $this->withChanges($page['data'])]);
    }

    public function getById(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $payment = $this->one(self::SELECT . " AND p.id = :id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$payment) {
            $this->notFound("Paiement introuvable");
        }
        return $this->withChanges([$payment])[0] + ['allocations' => $this->all(
            "SELECT document_type, document_id, allocated_amount FROM payment_allocations WHERE payment_id = :id",
            ['id' => $id]
        )];
    }

    /** Ajoute à chaque paiement (id) la monnaie rendue : change = [{currency_id, currency, amount, exchange_rate}] */
    public function withChanges(array $payments): array
    {
        if (!$payments) {
            return [];
        }
        $changes = [];
        $ids = implode(',', array_map('intval', array_column($payments, 'id')));
        foreach ($this->all(
            "SELECT x.payment_id, x.currency_id, c.code AS currency, x.amount, x.exchange_rate FROM payment_changes x
             JOIN currencies c ON c.id = x.currency_id WHERE x.payment_id IN ($ids) ORDER BY x.id"
        ) as $row) {
            $changes[$row['payment_id']][] = array_diff_key($row, ['payment_id' => 0]);
        }
        return array_map(fn($payment) => $payment + ['change' => $changes[$payment['id']] ?? []], $payments);
    }

    /** Remboursement d'un crédit : customer_credit_id, payment_method_id, amount, currency_id (sinon celle de la vente) */
    public function payCustomer(array $actor, array $params): int
    {
        $creditId = $this->requiredId($params, 'customer_credit_id');
        $credit = $this->one("SELECT sale_id FROM customer_credits WHERE id = :id AND shop_id = :shop_id", ['id' => $creditId, 'shop_id' => $actor['shop_id']]);
        if (!$credit) {
            $this->notFound("Crédit introuvable");
        }

        return $this->transaction(function () use ($actor, $params, $creditId, $credit) {
            $sale = (new Sale())->lock($actor, (int) $credit['sale_id']);
            $balance = $this->one("SELECT balance FROM customer_credits WHERE id = :id FOR UPDATE", ['id' => $creditId])['balance'];
            $payment = $this->settle($actor, 'receipt', $params, 'customer_credit', $creditId, $sale, $balance, "Crédit de la vente {$sale['reference']}");

            $this->insert('credit_payments', [
                'customer_credit_id' => $creditId,
                'payment_id' => $payment['id'],
                'amount' => $payment['allocated'],
                'payment_date' => $this->now(),
                'reference' => $payment['reference'],
                'notes' => $this->only($params, ['notes'])['notes'] ?? null,
                'received_by' => $actor['id']
            ]);
            (new Customer())->updateCredit((int) $sale['id'], $payment['allocated'], '0');
            return $payment['id'];
        });
    }

    /** Règlement d'un achat reçu : purchase_id, payment_method_id, amount, currency_id (sinon celle de l'achat) */
    public function paySupplier(array $actor, array $params): int
    {
        $purchaseId = $this->requiredId($params, 'purchase_id');
        return $this->transaction(function () use ($actor, $params, $purchaseId) {
            $purchase = (new Purchase())->lock($actor, $purchaseId);
            $account = $this->one("SELECT id, balance FROM supplier_accounts WHERE purchase_id = :id FOR UPDATE", ['id' => $purchaseId]);
            if (!$account) {
                $this->conflict("Cet achat n'a pas été reçu");
            }
            $payment = $this->settle($actor, 'disbursement', $params, 'supplier_account', (int) $account['id'], $purchase, $account['balance'], "Achat {$purchase['reference']}");
            (new Supplier())->updateAccount($purchaseId, $payment['allocated'], '0');
            return $payment['id'];
        });
    }

    /** Annule le règlement d'un crédit client ou d'un fournisseur ; la caisse reçoit le mouvement inverse */
    public function cancel(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $payment = $this->one("SELECT * FROM payments WHERE id = :id AND shop_id = :shop_id FOR UPDATE", ['id' => $id, 'shop_id' => $actor['shop_id']]);
            if (!$payment) {
                $this->notFound("Paiement introuvable");
            }
            if ($payment['status'] === 'cancelled') {
                $this->conflict("Ce paiement est déjà annulé");
            }
            $allocation = $this->one("SELECT * FROM payment_allocations WHERE payment_id = :id", ['id' => $id]);
            $amount = '-' . $allocation['allocated_amount'];

            if ($allocation['document_type'] === 'customer_credit') {
                $saleId = (int) $this->one("SELECT sale_id FROM customer_credits WHERE id = :id", ['id' => $allocation['document_id']])['sale_id'];
                (new Sale())->lock($actor, $saleId);
                (new Customer())->updateCredit($saleId, $amount, '0');
            } elseif ($allocation['document_type'] === 'supplier_account') {
                $purchaseId = (int) $this->one("SELECT purchase_id FROM supplier_accounts WHERE id = :id", ['id' => $allocation['document_id']])['purchase_id'];
                (new Purchase())->lock($actor, $purchaseId);
                (new Supplier())->updateAccount($purchaseId, $amount, '0');
            } elseif ($allocation['document_type'] === 'expense') {
                $this->conflict("Annulez plutôt la dépense : son paiement sera annulé avec elle");
            } else {
                $this->conflict("Le paiement d'une vente ne s'annule pas : enregistrez un retour");
            }

            $this->reverse($actor, $id);
        });
    }

    /** Marque le paiement annulé et rend l'argent à la caisse ; à appeler dans une transaction */
    public function reverse(array $actor, int $id): void
    {
        $payment = $this->one("SELECT * FROM payments WHERE id = :id FOR UPDATE", ['id' => $id]);
        $this->updateById('payments', $id, ['status' => 'cancelled']);
        if ($this->one("SELECT id FROM cash_transactions WHERE payment_id = :id LIMIT 1", ['id' => $id])) {
            $moves = [[$payment['transaction_type'] === 'receipt' ? 'out' : 'in', $payment]];
            foreach ($this->withChanges([$payment])[0]['change'] as $change) {
                $moves[] = [$payment['transaction_type'] === 'receipt' ? 'in' : 'out', $change];
            }
            // Les entrées d'abord : elles peuvent servir à couvrir la sortie
            usort($moves, fn($a, $b) => $a[0] <=> $b[0]);
            foreach ($moves as [$type, $move]) {
                (new CashSession())->addTransaction($actor, (int) $move['currency_id'], $id, $type, $move['amount'], "Annulation de {$payment['reference']}");
            }
        }
    }

    /**
     * Enregistre un paiement et l'affecte à un document ; à appeler dans une transaction.
     *
     * @param array  $params   payment_method_id, amount, currency_id (sinon celle du document), transaction_reference ;
     *                         change : [{currency_id, amount}], monnaie rendue en espèces, et allocated_amount (voir change())
     * @param array  $document currency_id et exchange_rate du document réglé
     * @param string $due      reste à régler, dans la devise du document
     * @return array id, reference, allocated
     */
    public function settle(array $actor, string $type, array $params, string $documentType, int $documentId, array $document, string $due, string $description): array
    {
        $method = (new PaymentMethod())->find($actor, $this->requiredId($params, 'payment_method_id'));
        if (!$method['is_active'] && !$this->tolerate('inactive', "Le mode de paiement {$method['name']} est désactivé", ['payment_method_id' => $method['id']])) {
            $this->conflict("Ce mode de paiement est désactivé");
        }
        $amount = $this->decimal($params, 'amount', 13, 2);
        $currencyId = isset($params['currency_id']) ? $this->requiredId($params, 'currency_id') : (int) $document['currency_id'];
        // Même devise que le document : même taux, pour solder exactement le reste dû
        $rate = $currencyId === (int) $document['currency_id']
            ? $document['exchange_rate']
            : (new ExchangeRate())->getRate((int) $actor['shop_id'], $currencyId);
        if ((float) $due <= 0) {
            $this->conflict("Il n'y a plus rien à payer");
        }
        $changes = [];
        $gap = '0';
        if (!empty($params['change'])) {
            if ($method['type'] !== 'cash') {
                $this->invalid("La monnaie ne se rend que sur un paiement en espèces");
            }
            [$allocated, $changes, $gap] = $this->change($actor, $params, $amount, $currencyId, $rate, $document['exchange_rate'], $due);
        } else {
            $allocated = $this->convert($amount, $rate, $document['exchange_rate'], $due);
        }

        $reference = (new Sequence())->next((int) $actor['shop_id'], 'PAI');
        $id = $this->insert('payments', [
            'shop_id' => $actor['shop_id'],
            'payment_method_id' => $method['id'],
            'currency_id' => $currencyId,
            'reference' => $reference,
            'transaction_type' => $type,
            'amount' => $amount,
            'exchange_rate' => $rate,
            'change_gap' => $gap,
            'payment_date' => $this->now(),
            'transaction_reference' => $this->only($params, ['transaction_reference'])['transaction_reference'] ?? null,
            'received_by' => $actor['id']
        ]);
        $this->insert('payment_allocations', [
            'payment_id' => $id, 'document_type' => $documentType, 'document_id' => $documentId, 'allocated_amount' => $allocated
        ]);
        if ($method['type'] === 'cash') {
            (new CashSession())->addTransaction($actor, $currencyId, $id, $type === 'receipt' ? 'in' : 'out', $amount, $description);
        }
        foreach ($changes as $change) {
            $this->insert('payment_changes', $change + ['payment_id' => $id]);
            (new CashSession())->addTransaction($actor, $change['currency_id'], $id, $type === 'receipt' ? 'out' : 'in', $change['amount'], "Monnaie - $description");
        }
        return ['id' => $id, 'reference' => $reference, 'allocated' => $allocated];
    }

    /**
     * Monnaie d'un paiement en espèces, au taux du jour. Sans currency_id : devise du paiement ;
     * sans amount (dernière ligne seulement) : tout ce qu'il reste à rendre.
     * allocated_amount : part du document à régler, dans sa devise (sinon tout le reste dû).
     *
     * @return array [montant réglé, lignes de payment_changes, écart dans la devise de référence]
     */
    private function change(array $actor, array $params, string $amount, int $currencyId, string $rate, string $documentRate, string $due): array
    {
        $lines = $params['change'];
        if (!is_array($lines) || !array_is_list($lines) || array_filter($lines, fn($line) => !is_array($line))) {
            $this->invalid("Le champ change est invalide : [{currency_id, amount}]");
        }
        $allocated = $due;
        if (isset($params['allocated_amount'])) {
            $allocated = $this->decimal($params, 'allocated_amount', 13, 2);
            if ((float) $allocated <= 0) {
                $this->invalid("Le champ allocated_amount doit être supérieur à 0");
            }
            if ($this->one("SELECT CAST(:allocated AS DECIMAL(15,2)) > CAST(:due AS DECIMAL(15,2)) AS above", ['allocated' => $allocated, 'due' => $due])['above']) {
                $this->conflict("Le paiement dépasse le reste à payer ($due)");
            }
        }

        $shopId = (int) $actor['shop_id'];
        $currentRate = (new ExchangeRate())->getRate($shopId, $currencyId);
        // Reste à rendre, dans la devise de référence de la boutique
        $left = $this->one(
            "SELECT ROUND((CAST(:amount AS DECIMAL(15,2)) - CAST(:allocated AS DECIMAL(15,2)) * CAST(:document_rate AS DECIMAL(20,10)) / CAST(:rate AS DECIMAL(20,10)))
                    * CAST(:current_rate AS DECIMAL(20,10)), 10) AS value",
            ['amount' => $amount, 'allocated' => $allocated, 'document_rate' => $documentRate, 'rate' => $rate, 'current_rate' => $currentRate]
        )['value'];
        if ((float) $left <= 0) {
            $this->invalid("Il n'y a pas de monnaie à rendre sur ce paiement");
        }

        $changes = [];
        $highestRate = (float) $currentRate;
        foreach ($lines as $index => $line) {
            $lineCurrencyId = isset($line['currency_id']) ? $this->requiredId($line, 'currency_id') : $currencyId;
            $lineRate = (new ExchangeRate())->getRate($shopId, $lineCurrencyId);
            if (isset($line['amount'])) {
                $lineAmount = $this->decimal($line, 'amount', 13, 2);
            } elseif ($index === count($lines) - 1) {
                $lineAmount = $this->one("SELECT ROUND(CAST(:value AS DECIMAL(30,10)) / CAST(:rate AS DECIMAL(20,10)), 2) AS amount", ['value' => $left, 'rate' => $lineRate])['amount'];
            } else {
                $this->invalid("Seule la dernière ligne de change peut être sans amount");
            }
            if ((float) $lineAmount <= 0) {
                $this->invalid("Le montant de la monnaie rendue doit être supérieur à 0");
            }
            $left = $this->one(
                "SELECT CAST(:value AS DECIMAL(30,10)) - CAST(:amount AS DECIMAL(15,2)) * CAST(:rate AS DECIMAL(20,10)) AS value",
                ['value' => $left, 'amount' => $lineAmount, 'rate' => $lineRate]
            )['value'];
            $highestRate = max($highestRate, (float) $lineRate);
            $changes[] = ['currency_id' => $lineCurrencyId, 'amount' => $lineAmount, 'exchange_rate' => $lineRate];
        }

        // Toujours accepté : l'arrondi au centime ; au-delà, la tolérance choisie par la boutique
        $check = $this->one(
            "SELECT ROUND(CAST(:value AS DECIMAL(30,10)), 2) AS gap, c.code AS currency,
                    ABS(CAST(:value AS DECIMAL(30,10))) > GREATEST(s.change_tolerance, CAST(:cent AS DECIMAL(20,10))) AS refused
             FROM shops s JOIN currencies c ON c.id = s.currency_id WHERE s.id = :shop_id",
            ['value' => $left, 'cent' => number_format($highestRate / 100, 10, '.', ''), 'shop_id' => $shopId]
        );
        if ($check['refused']) {
            $gap = ltrim($check['gap'], '-') . ' ' . $check['currency'];
            $message = (float) $left > 0 ? "Il manque $gap dans la monnaie rendue" : "La monnaie rendue dépasse de $gap ce qui est dû";
            if (!$this->tolerate('change', $message, ['gap' => $check['gap']])) {
                $this->conflict($message);
            }
        }
        return [$allocated, $changes, $check['gap']];
    }

    /** Valeur du paiement dans la devise du document. Un dépassement est refusé, sauf l'arrondi au centime du paiement */
    private function convert(string $amount, string $rate, string $documentRate, string $due): string
    {
        $value = "CAST(:amount AS DECIMAL(15,2)) %s * CAST(:rate AS DECIMAL(20,10)) / CAST(:document_rate AS DECIMAL(20,10))";
        $row = $this->one(
            "SELECT ROUND(" . sprintf($value, '') . ", 2) AS allocated,
                    ROUND(" . sprintf($value, '') . ", 2) > CAST(:due AS DECIMAL(15,2)) AS above,
                    (CAST(:amount AS DECIMAL(15,2)) - 0.01) * CAST(:rate AS DECIMAL(20,10)) / CAST(:document_rate AS DECIMAL(20,10)) >= CAST(:due AS DECIMAL(15,2)) AS excess",
            ['amount' => $amount, 'rate' => $rate, 'document_rate' => $documentRate, 'due' => $due]
        );
        if ((float) $row['allocated'] <= 0) {
            $this->invalid("Le montant du paiement est trop petit");
        }
        if ($row['above'] && $row['excess']) {
            $this->conflict("Le paiement dépasse le reste à payer ($due) ; en espèces, indiquez la monnaie rendue (change)");
        }
        return $row['above'] ? $due : $row['allocated'];
    }
}
