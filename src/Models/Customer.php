<?php

namespace App\Models;

/** credit_limit est dans la devise de référence de la boutique ; 0 = pas de vente à crédit */
class Customer extends Model
{
    private const FIELDS = ['name', 'phone', 'email', 'address', 'notes'];

    /** Filtres facultatifs : search, active, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $where = "shop_id = :shop_id AND deleted_at IS NULL";
        $bind = ['shop_id' => $actor['shop_id']];
        $search = $this->only($params, ['search'])['search'] ?? null;
        if ($search !== null) {
            $where .= " AND (name LIKE :search OR phone LIKE :search)";
            $bind['search'] = $this->like($search);
        }
        if (isset($params['active'])) {
            $where .= " AND is_active = :active";
            $bind['active'] = $this->bool($params, 'active');
        }
        return $this->paginate("SELECT * FROM customers WHERE $where", "name, id", $bind, $params);
    }

    /** debts : reste dû par devise ; outstanding : total dans la devise de référence, comparé à credit_limit */
    public function getById(array $actor, array $params): array
    {
        $customer = $this->find($actor, $this->requiredId($params));
        return $customer + [
            'outstanding' => $this->outstanding((int) $customer['id']),
            'debts' => $this->all(
                "SELECT c.code AS currency, SUM(k.balance) AS balance FROM customer_credits k
                 JOIN sales s ON s.id = k.sale_id JOIN currencies c ON c.id = s.currency_id
                 WHERE k.customer_id = :id AND k.balance > 0 GROUP BY c.code ORDER BY c.code",
                ['id' => $customer['id']]
            )
        ];
    }

    /** Crédits par vente. Filtres facultatifs : customer_id, search (client, téléphone ou vente), unpaid, overdue, page, limit */
    public function getCredits(array $actor, array $params): array
    {
        $where = "k.shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];
        if (isset($params['customer_id'])) {
            $where .= " AND k.customer_id = :customer_id";
            $bind['customer_id'] = $this->requiredId($params, 'customer_id');
        }
        $search = $this->only($params, ['search'])['search'] ?? null;
        if ($search !== null) {
            $where .= " AND (u.name LIKE :search OR u.phone LIKE :search OR s.reference LIKE :search)";
            $bind['search'] = $this->like($search);
        }
        if (isset($params['unpaid']) && $this->bool($params, 'unpaid')) {
            $where .= " AND k.balance > 0";
        }
        if (isset($params['overdue']) && $this->bool($params, 'overdue')) {
            $where .= " AND k.balance > 0 AND k.due_date < CURDATE()";
        }
        return $this->paginate(
            "SELECT k.*, u.name AS customer_name, u.phone, s.reference AS sale_reference, c.code AS currency,
                    (k.balance > 0 AND k.due_date IS NOT NULL AND k.due_date < CURDATE()) AS is_overdue
             FROM customer_credits k JOIN customers u ON u.id = k.customer_id
             JOIN sales s ON s.id = k.sale_id JOIN currencies c ON c.id = s.currency_id WHERE $where",
            "k.due_date IS NULL, k.due_date, k.id",
            $bind,
            $params
        );
    }

    /** local_operation_id (UUID, facultatif) : renvoyer le même client ne le crée pas deux fois */
    public function create(array $actor, array $params): int
    {
        $localId = $this->uuid($params, 'local_operation_id');
        $existing = $localId === null ? null
            : $this->one("SELECT id FROM customers WHERE shop_id = :shop_id AND local_operation_id = :local_id", ['shop_id' => $actor['shop_id'], 'local_id' => $localId]);
        if ($existing) {
            return (int) $existing['id'];
        }
        $data = $this->required($params, ['name']) + $this->only($params, self::FIELDS) + ['local_operation_id' => $localId];
        $this->checkEmail($data);
        $limit = isset($params['credit_limit']) ? $this->decimal($params, 'credit_limit', 13, 2) : '0';
        if ((float) $limit > 0) {
            $this->checkPermission($actor, 'customer.credit');
        }
        return $this->transaction(function () use ($actor, $data, $limit) {
            $id = $this->insert('customers', $data + ['shop_id' => $actor['shop_id'], 'credit_limit' => $limit]);
            if ((float) $limit > 0) {
                $this->addLimitHistory($actor, $id, '0', $limit, null);
            }
            return $id;
        });
    }

    public function update(array $actor, array $params): void
    {
        $customer = $this->find($actor, $this->requiredId($params));
        $data = $this->only($params, self::FIELDS);
        if (array_key_exists('name', $data) && $data['name'] === null) {
            $this->invalid("Le champ name ne peut pas être vide");
        }
        $this->checkEmail($data);
        $this->updateById('customers', (int) $customer['id'], $data);
    }

    public function setCreditLimit(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $limit = $this->decimal($params, 'credit_limit', 13, 2);
        $reason = $this->only($params, ['reason'])['reason'] ?? null;
        $this->transaction(function () use ($actor, $id, $limit, $reason) {
            $customer = $this->lock($actor, $id);
            $this->updateById('customers', $id, ['credit_limit' => $limit]);
            $this->addLimitHistory($actor, $id, $customer['credit_limit'], $limit, $reason);
        });
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $customer = $this->find($actor, $this->requiredId($params));
        $this->updateById('customers', (int) $customer['id'], ['is_active' => (int) $active]);
    }

    /** Suppression logique : les ventes passées gardent leur client */
    public function delete(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $this->lock($actor, $id);
            if ((float) $this->outstanding($id) > 0) {
                $this->conflict("Ce client a encore une dette");
            }
            $this->run("UPDATE customers SET deleted_at = NOW() WHERE id = :id", ['id' => $id]);
        });
    }

    // ---- Crédit d'une vente (utilisé par Sale, SaleReturn et Payment) ---- //

    /** À appeler en premier dans une transaction : met en file les ventes à crédit d'un même client */
    public function lock(array $actor, int $id): array
    {
        $customer = $this->one(
            "SELECT * FROM customers WHERE id = :id AND shop_id = :shop_id FOR UPDATE",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        if (!$customer || ($customer['deleted_at'] !== null && !$this->tolerate('inactive', "Le client {$customer['name']} est supprimé", ['customer_id' => $id]))) {
            $this->notFound("Client introuvable");
        }
        return $customer;
    }

    /** Ouvre le crédit du reste à payer ; $customer vient de lock() */
    public function openCredit(array $actor, array $customer, int $saleId, string $due, string $rate, ?string $dueDate): void
    {
        $check = $this->one(
            "SELECT CAST(:outstanding AS DECIMAL(15,2)) + ROUND(CAST(:due AS DECIMAL(15,2)) * CAST(:rate AS DECIMAL(20,10)), 2)
                    <= CAST(:credit_limit AS DECIMAL(15,2)) AS allowed",
            ['outstanding' => $this->outstanding((int) $customer['id']), 'due' => $due, 'rate' => $rate, 'credit_limit' => $customer['credit_limit']]
        );
        if (!$check['allowed'] && !$this->can($actor, 'customer.over_limit') && !$this->tolerate(
            'credit_limit', "Limite de crédit dépassée pour {$customer['name']}", ['customer_id' => $customer['id'], 'due' => $due], ['credit_limit' => $customer['credit_limit']]
        )) {
            $this->conflict("Limite de crédit dépassée pour {$customer['name']}");
        }
        $this->insert('customer_credits', [
            'shop_id' => $actor['shop_id'],
            'customer_id' => $customer['id'],
            'sale_id' => $saleId,
            'reference' => (new Sequence())->next((int) $actor['shop_id'], 'CRE'),
            'initial_amount' => $due,
            'balance' => $due,
            'due_date' => $dueDate
        ]);
    }

    /**
     * Répercute un paiement (négatif si annulé) ou un retour sur le crédit et sur la vente.
     * Reste dû = montant initial - payé - retourné. La vente doit être verrouillée.
     */
    public function updateCredit(int $saleId, string $paid, string $returned): void
    {
        $bind = ['paid' => $paid, 'returned' => $returned, 'id' => $saleId];
        $delta = "CAST(:paid AS DECIMAL(15,2)) - CAST(:returned AS DECIMAL(15,2))";
        $this->run("UPDATE customer_credits SET paid_amount = paid_amount + CAST(:paid AS DECIMAL(15,2)), balance = balance - $delta WHERE sale_id = :id", $bind);
        $this->run("UPDATE sales SET paid_amount = paid_amount + CAST(:paid AS DECIMAL(15,2)), due_amount = due_amount - $delta WHERE id = :id", $bind);
        $this->run(
            "UPDATE customer_credits SET status = CASE
                WHEN balance > 0 AND paid_amount > 0 THEN 'partially_paid'
                WHEN balance > 0 THEN 'pending'
                WHEN paid_amount > 0 THEN 'paid'
                ELSE 'cancelled' END WHERE sale_id = :id",
            ['id' => $saleId]
        );
        $this->run(
            "UPDATE sales SET payment_status = CASE
                WHEN due_amount <= 0 THEN 'paid' WHEN paid_amount > 0 THEN 'partially_paid' ELSE 'unpaid' END WHERE id = :id",
            ['id' => $saleId]
        );
    }

    private function outstanding(int $id): string
    {
        return $this->one(
            "SELECT COALESCE(SUM(ROUND(k.balance * s.exchange_rate, 2)), 0) AS total FROM customer_credits k
             JOIN sales s ON s.id = k.sale_id WHERE k.customer_id = :id AND k.balance > 0",
            ['id' => $id]
        )['total'];
    }

    private function find(array $actor, int $id): array
    {
        $customer = $this->one(
            "SELECT * FROM customers WHERE id = :id AND shop_id = :shop_id AND deleted_at IS NULL",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $customer ?? $this->notFound("Client introuvable");
    }

    private function addLimitHistory(array $actor, int $id, string $old, string $new, ?string $reason): void
    {
        $this->insert('customer_credit_limits', [
            'customer_id' => $id, 'old_limit' => $old, 'new_limit' => $new, 'changed_by' => $actor['id'], 'reason' => $reason
        ]);
    }
}
