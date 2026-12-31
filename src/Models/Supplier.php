<?php

namespace App\Models;

class Supplier extends Model
{
    private const FIELDS = ['name', 'company_name', 'phone', 'email', 'address', 'tax_number', 'notes'];

    /** Filtres facultatifs : search, active, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $where = "shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];
        $search = $this->only($params, ['search'])['search'] ?? null;
        if ($search !== null) {
            $where .= " AND (name LIKE :search OR company_name LIKE :search OR phone LIKE :search)";
            $bind['search'] = $this->like($search);
        }
        if (isset($params['active'])) {
            $where .= " AND is_active = :active";
            $bind['active'] = $this->bool($params, 'active');
        }
        return $this->paginate("SELECT * FROM suppliers WHERE $where", "name, id", $bind, $params);
    }

    /** debts : reste à payer par devise ; un montant négatif est un avoir chez le fournisseur */
    public function getById(array $actor, array $params): array
    {
        $supplier = $this->find($actor, $this->requiredId($params));
        return $supplier + ['debts' => $this->all(
            "SELECT c.code AS currency, SUM(a.balance) AS balance FROM supplier_accounts a
             JOIN purchases p ON p.id = a.purchase_id JOIN currencies c ON c.id = p.currency_id
             WHERE a.supplier_id = :id AND a.balance <> 0 GROUP BY c.code ORDER BY c.code",
            ['id' => $supplier['id']]
        )];
    }

    /** Dettes par achat. Filtres facultatifs : supplier_id, unpaid, overdue, page, limit */
    public function getAccounts(array $actor, array $params): array
    {
        $where = "s.shop_id = :shop_id";
        $bind = ['shop_id' => $actor['shop_id']];
        if (isset($params['supplier_id'])) {
            $where .= " AND a.supplier_id = :supplier_id";
            $bind['supplier_id'] = $this->requiredId($params, 'supplier_id');
        }
        if (isset($params['unpaid']) && $this->bool($params, 'unpaid')) {
            $where .= " AND a.balance > 0";
        }
        if (isset($params['overdue']) && $this->bool($params, 'overdue')) {
            $where .= " AND a.balance > 0 AND a.due_date < CURDATE()";
        }
        return $this->paginate(
            "SELECT a.*, s.name AS supplier_name, p.reference AS purchase_reference, p.invoice_number, c.code AS currency,
                    (a.balance > 0 AND a.due_date IS NOT NULL AND a.due_date < CURDATE()) AS is_overdue
             FROM supplier_accounts a JOIN suppliers s ON s.id = a.supplier_id
             JOIN purchases p ON p.id = a.purchase_id JOIN currencies c ON c.id = p.currency_id WHERE $where",
            "a.due_date IS NULL, a.due_date, a.id",
            $bind,
            $params
        );
    }

    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['name']) + $this->only($params, self::FIELDS);
        $this->checkEmail($data);
        return $this->insert('suppliers', $data + ['shop_id' => $actor['shop_id']]);
    }

    public function update(array $actor, array $params): void
    {
        $supplier = $this->find($actor, $this->requiredId($params));
        $data = $this->only($params, self::FIELDS);
        if (array_key_exists('name', $data) && $data['name'] === null) {
            $this->invalid("Le champ name ne peut pas être vide");
        }
        $this->checkEmail($data);
        $this->updateById('suppliers', (int) $supplier['id'], $data);
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $supplier = $this->find($actor, $this->requiredId($params));
        $this->updateById('suppliers', (int) $supplier['id'], ['is_active' => (int) $active]);
    }

    /** Refusé par les clés étrangères s'il a déjà des achats : il faut alors le désactiver */
    public function delete(array $actor, array $params): void
    {
        $supplier = $this->find($actor, $this->requiredId($params));
        $this->run("DELETE FROM suppliers WHERE id = :id", ['id' => $supplier['id']]);
    }

    public function checkActive(array $actor, int $id): void
    {
        if (!$this->find($actor, $id)['is_active']) {
            $this->conflict("Ce fournisseur est désactivé");
        }
    }

    /**
     * Répercute un paiement (négatif si annulé) ou un retour sur la dette et sur l'achat.
     * L'achat doit être verrouillé.
     */
    public function updateAccount(int $purchaseId, string $paid, string $returned): void
    {
        $this->run(
            "UPDATE supplier_accounts SET total_amount = total_amount - CAST(:returned AS DECIMAL(15,2)), paid_amount = paid_amount + CAST(:paid AS DECIMAL(15,2)),
                    balance = balance - CAST(:paid AS DECIMAL(15,2)) - CAST(:returned AS DECIMAL(15,2)) WHERE purchase_id = :id",
            ['paid' => $paid, 'returned' => $returned, 'id' => $purchaseId]
        );
        $this->run(
            "UPDATE supplier_accounts SET status = CASE
                WHEN balance > 0 AND paid_amount > 0 THEN 'partially_paid'
                WHEN balance > 0 THEN 'pending'
                WHEN paid_amount > 0 THEN 'paid'
                ELSE 'cancelled' END
             WHERE purchase_id = :id",
            ['id' => $purchaseId]
        );
        $this->run(
            "UPDATE purchases p JOIN supplier_accounts a ON a.purchase_id = p.id SET p.paid_amount = a.paid_amount,
                    p.status = CASE WHEN a.paid_amount <= 0 THEN 'received' WHEN a.balance > 0 THEN 'partially_paid' ELSE 'paid' END
             WHERE p.id = :id",
            ['id' => $purchaseId]
        );
    }

    private function find(array $actor, int $id): array
    {
        $supplier = $this->one(
            "SELECT * FROM suppliers WHERE id = :id AND shop_id = :shop_id",
            ['id' => $id, 'shop_id' => $actor['shop_id']]
        );
        return $supplier ?? $this->notFound("Fournisseur introuvable");
    }
}
