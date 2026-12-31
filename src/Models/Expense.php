<?php

namespace App\Models;

/**
 * Dépense de la boutique : pending (à payer), validated (payée) ou cancelled.
 * Elle se paie en une seule fois et ne se modifie pas : annuler et recommencer.
 */
class Expense extends Model
{
    private const SELECT = "SELECT e.*, k.name AS category_name, c.code AS currency, u.name AS created_by_name FROM expenses e
                            JOIN expense_categories k ON k.id = e.expense_category_id JOIN currencies c ON c.id = e.currency_id
                            JOIN users u ON u.id = e.created_by WHERE e.shop_id = :shop_id";

    /** Filtres facultatifs : search, expense_category_id, status, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        $filters = $this->only($params, ['search', 'status']);
        if (isset($filters['search'])) {
            $sql .= " AND (e.reference LIKE :search OR e.description LIKE :search)";
            $bind['search'] = $this->like($filters['search']);
        }
        if (isset($filters['status'])) {
            $sql .= " AND e.status = :status";
            $bind['status'] = $filters['status'];
        }
        if (isset($params['expense_category_id'])) {
            $sql .= " AND e.expense_category_id = :category_id";
            $bind['category_id'] = $this->requiredId($params, 'expense_category_id');
        }
        [$dates, $dateBind] = $this->period($params, 'e.expense_date');
        return $this->paginate($sql . $dates, "e.expense_date DESC, e.id DESC", $bind + $dateBind, $params);
    }

    public function getById(array $actor, array $params): array
    {
        $expense = $this->one(self::SELECT . " AND e.id = :id", ['id' => $this->requiredId($params), 'shop_id' => $actor['shop_id']]);
        if (!$expense) {
            $this->notFound("Dépense introuvable");
        }
        $payment = $expense['payment_id'] === null ? null
            : (new Payment())->getById($actor, ['id' => $expense['payment_id']]);
        return $expense + ['payment' => $payment];
    }

    /**
     * expense_category_id, description, amount, currency_id (sinon celle de la boutique), expense_date (sinon aujourd'hui).
     * payment : voir pay() ; sans payment, la dépense reste à payer.
     */
    public function create(array $actor, array $params): int
    {
        $data = $this->required($params, ['description']);
        $category = (new ExpenseCategory())->find($actor, $this->requiredId($params, 'expense_category_id'));
        if (!$category['is_active']) {
            $this->conflict("Cette catégorie de dépense est désactivée");
        }
        $amount = $this->decimal($params, 'amount', 13, 2);
        if ((float) $amount <= 0) {
            $this->invalid("Le montant doit être supérieur à 0");
        }
        $today = $this->today();
        $date = isset($params['expense_date']) ? $this->date($params, 'expense_date') : $today;
        if ($date > $today) {
            $this->invalid("La date de la dépense ne peut pas être dans le futur");
        }
        $currencyId = isset($params['currency_id']) ? $this->requiredId($params, 'currency_id') : $this->shopCurrencyId($actor);
        $rate = (new ExchangeRate())->getRate((int) $actor['shop_id'], $currencyId);

        return $this->transaction(function () use ($actor, $params, $data, $category, $amount, $date, $currencyId, $rate) {
            $id = $this->insert('expenses', $data + [
                'shop_id' => $actor['shop_id'],
                'expense_category_id' => $category['id'],
                'currency_id' => $currencyId,
                'exchange_rate' => $rate,
                'reference' => (new Sequence())->next((int) $actor['shop_id'], 'DEP'),
                'amount' => $amount,
                'expense_date' => $date,
                'created_by' => $actor['id']
            ]);
            if (isset($params['payment'])) {
                $this->settle($actor, $this->lock($actor, $id), $params['payment']);
            }
            return $id;
        });
    }

    /**
     * payment : {payment_method_id, amount, currency_id, transaction_reference, change} ;
     * sans amount, le montant exact de la dépense dans sa devise.
     */
    public function pay(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id, $params) {
            $expense = $this->lock($actor, $id);
            if ($expense['status'] !== 'pending') {
                $this->conflict($expense['status'] === 'cancelled' ? "Cette dépense est annulée" : "Cette dépense est déjà payée");
            }
            // Le taux définitif est celui du jour du paiement
            $expense['exchange_rate'] = (new ExchangeRate())->getRate((int) $actor['shop_id'], (int) $expense['currency_id']);
            $this->updateById('expenses', $id, ['exchange_rate' => $expense['exchange_rate']]);
            $this->settle($actor, $expense, $params['payment'] ?? null);
        });
    }

    /** Annule la dépense et, si elle était payée, son paiement */
    public function cancel(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $this->transaction(function () use ($actor, $id) {
            $expense = $this->lock($actor, $id);
            if ($expense['status'] === 'cancelled') {
                $this->conflict("Cette dépense est déjà annulée");
            }
            if ($expense['payment_id'] !== null) {
                (new Payment())->reverse($actor, (int) $expense['payment_id']);
            }
            $this->updateById('expenses', $id, ['status' => 'cancelled']);
        });
    }

    private function settle(array $actor, array $expense, $payment): void
    {
        if (!is_array($payment)) {
            $this->invalid("Le champ payment est obligatoire (payment_method_id)");
        }
        $sameCurrency = !isset($payment['currency_id']) || $this->requiredId($payment, 'currency_id') === (int) $expense['currency_id'];
        if (!isset($payment['amount']) && $sameCurrency && empty($payment['change'])) {
            $payment['amount'] = $expense['amount'];
        }
        $paid = (new Payment())->settle(
            $actor, 'disbursement', $payment, 'expense', (int) $expense['id'], $expense, $expense['amount'], "Dépense {$expense['reference']}"
        );
        if ((float) $paid['allocated'] !== (float) $expense['amount']) {
            $this->conflict("Une dépense se paie en une seule fois : le paiement doit couvrir {$expense['amount']}");
        }
        $this->updateById('expenses', (int) $expense['id'], ['payment_id' => $paid['id'], 'status' => 'validated']);
    }

    private function lock(array $actor, int $id): array
    {
        $expense = $this->one("SELECT * FROM expenses WHERE id = :id AND shop_id = :shop_id FOR UPDATE", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        return $expense ?? $this->notFound("Dépense introuvable");
    }
}
