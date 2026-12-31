<?php

namespace App\Models;

/**
 * Chiffres de la boutique, dans sa devise de référence. Chaque opération compte à sa propre date et à son propre taux.
 *
 * La TVA encaissée n'est pas un gain : ventes, retours et marges sont hors TVA, et tax donne la TVA à part.
 *
 *   ventes nettes = ventes - retours clients
 *   marge         = ventes nettes - coût des produits vendus (moins celui des retours remis en stock)
 *   résultat      = marge - dépenses payées - pertes et casse
 *
 * Coûts, marge, résultat et valeur du stock exigent product.cost.
 */
class Dashboard extends Model
{
    private const COSTS = ['cost', 'margin', 'margin_rate', 'losses', 'result', 'stock_value'];

    /** date_from, date_to : par défaut, du 1er du mois à aujourd'hui */
    public function summary(array $actor, array $params): array
    {
        $params = $this->dates($params);
        [$ledger, $bind] = $this->ledger($actor, $params);
        $totals = $this->one("SELECT " . self::totals() . " FROM ($ledger) t", $bind);

        return $this->visible($actor, [
            'date_from' => $params['date_from'],
            'date_to' => $params['date_to'],
            'currency' => $this->one("SELECT c.code FROM shops s JOIN currencies c ON c.id = s.currency_id WHERE s.id = :id", ['id' => $actor['shop_id']])['code']
        ] + $totals + [
            'payments' => $this->payments($actor, $params),
            'cash_movements' => $this->cashMovements($actor, $params),
            'now' => $this->visible($actor, $this->situation($actor))
        ]);
    }

    /** Courbe par jour ou par mois (group = day | month), périodes vides comprises */
    public function evolution(array $actor, array $params): array
    {
        $params = $this->dates($params);
        $group = $this->only($params, ['group'])['group'] ?? 'day';
        if (!in_array($group, ['day', 'month'], true)) {
            $this->invalid("Le champ group doit être : day, month");
        }
        $format = $group === 'day' ? 'Y-m-d' : 'Y-m';
        $start = new \DateTimeImmutable($params['date_from']);
        $end = new \DateTimeImmutable($params['date_to']);
        if ($start->diff($end)->days > ($group === 'day' ? 366 : 3660)) {
            $this->invalid($group === 'day' ? "Période trop longue : un an au maximum par jour" : "Période trop longue : dix ans au maximum");
        }

        [$ledger, $bind] = $this->ledger($actor, $params);
        $sqlFormat = $group === 'day' ? '%Y-%m-%d' : '%Y-%m';
        $rows = array_column($this->all(
            "SELECT DATE_FORMAT(t.day, '$sqlFormat') AS period, " . self::totals() . " FROM ($ledger) t GROUP BY DATE_FORMAT(t.day, '$sqlFormat')",
            $bind
        ), null, 'period');
        $empty = $this->one("SELECT " . self::totals() . " FROM (SELECT NULL AS day, 0 AS sale_count, 0 AS sales, 0 AS returns, 0 AS cost, 0 AS expenses, 0 AS losses, 0 AS tax) t");

        $data = [];
        for ($date = $group === 'day' ? $start : $start->modify('first day of this month'); $date <= $end; $date = $date->modify("+1 $group")) {
            $period = $date->format($format);
            $data[] = $this->visible($actor, $rows[$period] ?? ['period' => $period] + $empty);
        }
        return $data;
    }

    /** Produits les plus vendus, retours déduits. order = amount | quantity | margin, limit (10 par défaut) */
    public function topProducts(array $actor, array $params): array
    {
        $params = $this->dates($params);
        $order = $this->only($params, ['order'])['order'] ?? 'amount';
        if (!in_array($order, ['amount', 'quantity', 'margin'], true)) {
            $this->invalid("Le champ order doit être : amount, quantity, margin");
        }
        if ($order === 'margin') {
            $this->checkPermission($actor, 'product.cost');
        }
        $limit = isset($params['limit']) ? min($this->requiredId($params, 'limit'), 100) : 10;
        [$sold, $bind] = $this->period($params, 's.sale_date');
        [$returned] = $this->period($params, 'r.return_date');

        $rows = $this->all(
            "SELECT p.id AS product_id, p.name, u.abbreviation AS unit, SUM(t.quantity) AS quantity,
                    ROUND(SUM(t.amount), 2) AS amount, ROUND(SUM(t.cost), 2) AS cost, ROUND(SUM(t.amount) - SUM(t.cost), 2) AS margin
             FROM (
                SELECT i.product_id, i.base_quantity AS quantity,
                       IF(s.subtotal > 0, i.total * (s.total_amount - s.tax_amount) / s.subtotal * s.exchange_rate, 0) AS amount,
                       i.base_quantity * i.unit_cost AS cost
                FROM sales s JOIN sale_items i ON i.sale_id = s.id
                WHERE s.shop_id = :shop_id AND s.status = 'validated'$sold
                UNION ALL
                SELECT x.product_id, -x.quantity * i.conversion_factor, -IF(r.total_amount > 0, x.total * (r.total_amount - r.tax_amount) / r.total_amount, 0) * s.exchange_rate,
                       IF(x.is_restockable, -x.quantity * i.conversion_factor * i.unit_cost, 0)
                FROM sale_returns r JOIN sales s ON s.id = r.sale_id JOIN sale_return_items x ON x.sale_return_id = r.id
                JOIN sale_items i ON i.id = x.sale_item_id
                WHERE r.shop_id = :shop_id AND r.status = 'validated'$returned
             ) t JOIN products p ON p.id = t.product_id JOIN units u ON u.id = p.base_unit_id
             GROUP BY p.id, p.name, u.abbreviation ORDER BY $order DESC, p.id LIMIT $limit",
            $bind + ['shop_id' => $actor['shop_id']]
        );
        return array_map(fn($row) => $this->visible($actor, $row), $rows);
    }

    /** Dépenses payées, par catégorie */
    public function expenses(array $actor, array $params): array
    {
        [$dates, $bind] = $this->period($this->dates($params), 'e.expense_date');
        return $this->all(
            "SELECT k.id AS expense_category_id, k.name, COUNT(*) AS count, SUM(e.base_amount) AS amount
             FROM expenses e JOIN expense_categories k ON k.id = e.expense_category_id
             WHERE e.shop_id = :shop_id AND e.status = 'validated'$dates GROUP BY k.id, k.name ORDER BY amount DESC, k.name",
            $bind + ['shop_id' => $actor['shop_id']]
        );
    }

    /** Une ligne par opération de la période : day, sale_count, sales, returns, cost, expenses, losses, tax */
    private function ledger(array $actor, array $params): array
    {
        [$sales, $bind] = $this->period($params, 's.sale_date');
        [$returns] = $this->period($params, 'r.return_date');
        [$expenses] = $this->period($params, 'e.expense_date');
        [$losses] = $this->period($params, 'm.created_at');

        return ["SELECT DATE(s.sale_date) AS day, 1 AS sale_count, ROUND((s.total_amount - s.tax_amount) * s.exchange_rate, 2) AS sales, 0 AS returns, 0 AS cost, 0 AS expenses, 0 AS losses,
                        ROUND(s.tax_amount * s.exchange_rate, 2) AS tax
                 FROM sales s WHERE s.shop_id = :shop_id AND s.status = 'validated'$sales
                 UNION ALL
                 SELECT DATE(s.sale_date), 0, 0, 0, i.base_quantity * i.unit_cost, 0, 0, 0
                 FROM sales s JOIN sale_items i ON i.sale_id = s.id WHERE s.shop_id = :shop_id AND s.status = 'validated'$sales
                 UNION ALL
                 SELECT DATE(r.return_date), 0, 0, ROUND((r.total_amount - r.tax_amount) * s.exchange_rate, 2), 0, 0, 0, -ROUND(r.tax_amount * s.exchange_rate, 2)
                 FROM sale_returns r JOIN sales s ON s.id = r.sale_id WHERE r.shop_id = :shop_id AND r.status = 'validated'$returns
                 UNION ALL
                 SELECT DATE(r.return_date), 0, 0, 0, -x.quantity * i.conversion_factor * i.unit_cost, 0, 0, 0
                 FROM sale_returns r JOIN sale_return_items x ON x.sale_return_id = r.id JOIN sale_items i ON i.id = x.sale_item_id
                 WHERE r.shop_id = :shop_id AND r.status = 'validated' AND x.is_restockable = 1$returns
                 UNION ALL
                 SELECT e.expense_date, 0, 0, 0, 0, e.base_amount, 0, 0
                 FROM expenses e WHERE e.shop_id = :shop_id AND e.status = 'validated'$expenses
                 UNION ALL
                 SELECT DATE(m.created_at), 0, 0, 0, 0, 0, m.quantity_out * m.unit_cost, 0
                 FROM stock_movements m WHERE m.shop_id = :shop_id AND m.movement_type IN ('damage', 'loss')$losses",
            $bind + ['shop_id' => $actor['shop_id']]];
    }

    private static function totals(): string
    {
        $sum = fn(string $sql) => "COALESCE(ROUND($sql, 2), 0)";
        $net = "SUM(t.sales) - SUM(t.returns)";
        return "COALESCE(SUM(t.sale_count), 0) AS sale_count, " . $sum("SUM(t.sales)") . " AS sales, " . $sum("SUM(t.returns)") . " AS returns, "
            . $sum($net) . " AS net_sales, " . $sum("SUM(t.cost)") . " AS cost, " . $sum("$net - SUM(t.cost)") . " AS margin, "
            . "ROUND(($net - SUM(t.cost)) * 100 / NULLIF($net, 0), 2) AS margin_rate, "
            . $sum("SUM(t.tax)") . " AS tax, " . $sum("SUM(t.expenses)") . " AS expenses, " . $sum("SUM(t.losses)") . " AS losses, "
            . $sum("$net - SUM(t.cost) - SUM(t.expenses) - SUM(t.losses)") . " AS result";
    }

    /** Argent reçu et sorti par mode et par devise ; change_net : monnaie reçue - monnaie rendue */
    private function payments(array $actor, array $params): array
    {
        [$dates, $bind] = $this->period($params, 'p.payment_date');
        return $this->all(
            "SELECT m.id AS payment_method_id, m.name AS method_name, m.type AS method_type, c.code AS currency,
                    SUM(t.received) AS received, SUM(t.disbursed) AS disbursed, SUM(t.change_net) AS change_net,
                    SUM(t.received) - SUM(t.disbursed) + SUM(t.change_net) AS net
             FROM (
                SELECT p.payment_method_id, p.currency_id, IF(p.transaction_type = 'receipt', p.amount, 0) AS received,
                       IF(p.transaction_type = 'disbursement', p.amount, 0) AS disbursed, 0 AS change_net
                FROM payments p WHERE p.shop_id = :shop_id AND p.status = 'validated'$dates
                UNION ALL
                SELECT p.payment_method_id, x.currency_id, 0, 0, IF(p.transaction_type = 'receipt', -x.amount, x.amount)
                FROM payments p JOIN payment_changes x ON x.payment_id = p.id WHERE p.shop_id = :shop_id AND p.status = 'validated'$dates
             ) t JOIN payment_methods m ON m.id = t.payment_method_id JOIN currencies c ON c.id = t.currency_id
             GROUP BY m.id, m.name, m.type, c.id, c.code ORDER BY m.id, c.id",
            $bind + ['shop_id' => $actor['shop_id']]
        );
    }

    /** Entrées et sorties de caisse hors paiement, annulations exclues : elles ne changent pas le résultat */
    private function cashMovements(array $actor, array $params): array
    {
        [$dates, $bind] = $this->period($params, 't.transaction_date');
        return $this->all(
            "SELECT t.category, t.transaction_type, c.code AS currency, COUNT(*) AS count, SUM(t.amount) AS amount
             FROM cash_transactions t JOIN cash_sessions s ON s.id = t.cash_session_id JOIN currencies c ON c.id = s.currency_id
             WHERE s.shop_id = :shop_id AND t.category IS NOT NULL AND t.reverses_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM cash_transactions x WHERE x.reverses_id = t.id)$dates
             GROUP BY t.category, t.transaction_type, c.id, c.code ORDER BY t.category, c.id",
            $bind + ['shop_id' => $actor['shop_id']]
        );
    }

    /** Situation actuelle, sans rapport avec la période */
    private function situation(array $actor): array
    {
        $shop = ['shop_id' => $actor['shop_id']];
        $stock = $this->one(
            "SELECT COALESCE(SUM(COALESCE(b.quantity, 0) <= p.min_stock), 0) AS low_stock_count, COALESCE(SUM(COALESCE(b.quantity, 0) <= 0), 0) AS out_of_stock_count,
                    COALESCE(ROUND(SUM(GREATEST(COALESCE(b.quantity, 0), 0) * p.purchase_price), 2), 0) AS stock_value
             FROM products p LEFT JOIN stock_balances b ON b.product_id = p.id AND b.shop_id = p.shop_id
             WHERE p.shop_id = :shop_id AND p.deleted_at IS NULL",
            $shop
        );
        $debt = "COALESCE(SUM(ROUND(k.balance * d.exchange_rate, 2)), 0) AS total,
                 COALESCE(SUM(IF(k.due_date < CURDATE(), ROUND(k.balance * d.exchange_rate, 2), 0)), 0) AS overdue";
        return $stock + [
            'customer_debts' => $this->one(
                "SELECT COUNT(DISTINCT k.customer_id) AS count, $debt FROM customer_credits k JOIN sales d ON d.id = k.sale_id
                 WHERE k.shop_id = :shop_id AND k.balance > 0",
                $shop
            ),
            'supplier_debts' => $this->one(
                "SELECT COUNT(DISTINCT k.supplier_id) AS count, $debt FROM supplier_accounts k JOIN purchases d ON d.id = k.purchase_id
                 WHERE d.shop_id = :shop_id AND k.balance > 0",
                $shop
            ),
            'pending_expenses' => $this->one(
                "SELECT COUNT(*) AS count, COALESCE(SUM(base_amount), 0) AS total FROM expenses WHERE shop_id = :shop_id AND status = 'pending'",
                $shop
            ),
            'sync_conflicts' => (int) $this->one(
                "SELECT COUNT(*) AS count FROM sync_conflicts x JOIN sync_operations o ON o.id = x.sync_operation_id
                 WHERE o.shop_id = :shop_id AND x.resolution = 'pending'",
                $shop
            )['count'],
            'open_cash' => $this->all(
                "SELECT c.code AS currency, COUNT(*) AS sessions, SUM(s.expected_amount) AS amount FROM cash_sessions s
                 JOIN currencies c ON c.id = s.currency_id WHERE s.shop_id = :shop_id AND s.status = 'open' GROUP BY c.id, c.code ORDER BY c.id",
                $shop
            )
        ];
    }

    private function dates(array $params): array
    {
        $today = $this->today();
        $params['date_to'] = isset($params['date_to']) ? $this->date($params, 'date_to') : $today;
        $params['date_from'] = isset($params['date_from']) ? $this->date($params, 'date_from') : substr(min($today, $params['date_to']), 0, 8) . '01';
        if ($params['date_from'] > $params['date_to']) {
            $this->invalid("date_from doit être avant date_to");
        }
        return $params;
    }

    private function visible(array $actor, array $row): array
    {
        return $this->can($actor, 'product.cost') ? $row : array_diff_key($row, array_flip(self::COSTS));
    }
}
