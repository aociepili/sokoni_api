<?php

namespace App\Models;

/**
 * Session de caisse : un utilisateur, une devise. expected_amount est tenu à jour à chaque
 * mouvement (ouverture + entrées - sorties) et comparé au montant compté à la fermeture.
 */
class CashSession extends Model
{
    private const SELECT = "SELECT s.*, c.code AS currency, u.name AS user_name FROM cash_sessions s
                            JOIN currencies c ON c.id = s.currency_id JOIN users u ON u.id = s.user_id WHERE s.shop_id = :shop_id";

    /** Filtres facultatifs : status, user_id, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        $status = $this->only($params, ['status'])['status'] ?? null;
        if ($status !== null) {
            $sql .= " AND s.status = :status";
            $bind['status'] = $status;
        }
        if (isset($params['user_id'])) {
            $sql .= " AND s.user_id = :user_id";
            $bind['user_id'] = $this->requiredId($params, 'user_id');
        }
        return $this->paginate($sql, "s.id DESC", $bind, $params);
    }

    /** Sessions ouvertes de l'utilisateur connecté */
    public function getCurrent(array $actor): array
    {
        return $this->all(
            self::SELECT . " AND s.user_id = :user_id AND s.status = 'open' ORDER BY s.id",
            ['shop_id' => $actor['shop_id'], 'user_id' => $actor['id']]
        );
    }

    public function getById(array $actor, array $params): array
    {
        $session = $this->one(self::SELECT . " AND s.id = :id", ['id' => $this->requiredId($params), 'shop_id' => $actor['shop_id']]);
        if (!$session) {
            $this->notFound("Session de caisse introuvable");
        }
        $this->checkOwner($actor, $session);
        return $session + ['transactions' => $this->all(
            "SELECT t.*, p.reference AS payment_reference FROM cash_transactions t LEFT JOIN payments p ON p.id = t.payment_id
             WHERE t.cash_session_id = :id ORDER BY t.id",
            ['id' => $session['id']]
        )];
    }

    public function open(array $actor, array $params): int
    {
        $currencyId = isset($params['currency_id']) ? $this->requiredId($params, 'currency_id') : $this->shopCurrencyId($actor);
        (new Currency())->checkActive($currencyId);
        $amount = $this->decimal($params, 'opening_amount', 13, 2);

        return $this->transaction(function () use ($actor, $currencyId, $amount) {
            // Verrou sur l'utilisateur : jamais deux sessions ouvertes dans la même devise
            $this->one("SELECT id FROM users WHERE id = :id FOR UPDATE", ['id' => $actor['id']]);
            if ($this->findOpen($actor, $currencyId)) {
                $this->conflict("Vous avez déjà une caisse ouverte dans cette devise");
            }
            return $this->insert('cash_sessions', [
                'shop_id' => $actor['shop_id'],
                'user_id' => $actor['id'],
                'currency_id' => $currencyId,
                'reference' => (new Sequence())->next((int) $actor['shop_id'], 'CAI'),
                'opening_amount' => $amount,
                'expected_amount' => $amount,
                'opened_at' => $this->now()
            ]);
        });
    }

    public function close(array $actor, array $params): array
    {
        $id = $this->requiredId($params);
        $amount = $this->decimal($params, 'closing_amount', 13, 2);

        return $this->transaction(function () use ($actor, $id, $amount) {
            $session = $this->lock($actor, $id);
            if ($session['status'] !== 'open') {
                $this->conflict("Cette caisse est déjà fermée");
            }
            $this->run(
                "UPDATE cash_sessions SET status = 'closed', closing_amount = :amount, closed_at = NOW(),
                        difference = CAST(:amount AS DECIMAL(15,2)) - expected_amount WHERE id = :id",
                ['amount' => $amount, 'id' => $id]
            );
            return $this->one("SELECT expected_amount, closing_amount, difference FROM cash_sessions WHERE id = :id", ['id' => $id]);
        });
    }

    /** Mouvement d'espèces lié à un paiement ; à appeler dans sa transaction */
    public function addTransaction(array $actor, int $currencyId, int $paymentId, string $type, string $amount, string $description): void
    {
        $this->write($actor, $this->lockCurrent($actor, $currencyId), $type, $amount, $description, ['payment_id' => $paymentId]);
    }

    /** Verrouille la caisse ouverte de l'utilisateur dans cette devise */
    public function lockCurrent(array $actor, int $currencyId): array
    {
        return $this->findOpen($actor, $currencyId) ?? $this->conflict("Ouvrez d'abord votre caisse dans cette devise");
    }

    /** Verrouille une caisse : la sienne, ou celle d'un autre avec cash.manage */
    public function lock(array $actor, int $id): array
    {
        $session = $this->one("SELECT * FROM cash_sessions WHERE id = :id AND shop_id = :shop_id FOR UPDATE", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$session) {
            $this->notFound("Session de caisse introuvable");
        }
        $this->checkOwner($actor, $session);
        return $session;
    }

    public function expected(int $id): string
    {
        return $this->one("SELECT expected_amount FROM cash_sessions WHERE id = :id", ['id' => $id])['expected_amount'];
    }

    /** Ajoute un mouvement à une caisse ouverte et verrouillée ; $link : payment_id, ou category, reference, reverses_id */
    public function write(array $actor, array $session, string $type, string $amount, string $description, array $link): int
    {
        if ($type === 'out' && (float) $session['expected_amount'] < (float) $amount && !$this->tolerate(
            'cash', "La caisse {$session['reference']} n'avait pas assez d'espèces", ['amount' => $amount], ['expected_amount' => $session['expected_amount']]
        )) {
            $this->conflict("Il n'y a pas assez d'espèces dans la caisse");
        }
        $id = $this->insert('cash_transactions', $link + [
            'cash_session_id' => $session['id'],
            'transaction_type' => $type,
            'description' => $description,
            'amount' => $amount,
            'transaction_date' => $this->now(),
            'created_by' => $actor['id']
        ]);
        $sign = $type === 'in' ? '+' : '-';
        $this->run(
            "UPDATE cash_sessions SET expected_amount = expected_amount $sign CAST(:amount AS DECIMAL(15,2)) WHERE id = :id",
            ['amount' => $amount, 'id' => $session['id']]
        );
        return $id;
    }

    private function findOpen(array $actor, int $currencyId): ?array
    {
        return $this->one(
            "SELECT * FROM cash_sessions WHERE shop_id = :shop_id AND user_id = :user_id AND currency_id = :currency_id AND status = 'open' LIMIT 1 FOR UPDATE",
            ['shop_id' => $actor['shop_id'], 'user_id' => $actor['id'], 'currency_id' => $currencyId]
        );
    }

    private function checkOwner(array $actor, array $session): void
    {
        if ((int) $session['user_id'] !== (int) $actor['id'] && !$this->can($actor, 'cash.manage')) {
            $this->notFound("Session de caisse introuvable");
        }
    }
}
