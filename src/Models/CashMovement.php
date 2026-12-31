<?php

namespace App\Models;

/**
 * Entrées et sorties d'espèces hors vente, achat et dépense : elles déplacent de l'argent
 * sans rien gagner ni perdre, et ne comptent donc pas dans le résultat.
 */
class CashMovement extends Model
{
    // category => [sens, description par défaut]
    private const CATEGORIES = [
        'contribution'    => ['in', "Apport du propriétaire"],
        'withdrawal'      => ['out', "Retrait du propriétaire"],
        'bank_deposit'    => ['out', "Dépôt à la banque"],
        'bank_withdrawal' => ['in', "Retrait de la banque"],
        'other_in'        => ['in', null],
        'other_out'       => ['out', null],
    ];

    private const SELECT = "SELECT t.id, t.cash_session_id, s.reference AS session_reference, s.status AS session_status, t.transaction_type,
                                   t.category, t.reference, t.description, t.amount, c.code AS currency, t.transaction_date,
                                   t.created_by, u.name AS created_by_name,
                                   EXISTS (SELECT 1 FROM cash_transactions x WHERE x.reverses_id = t.id) AS is_cancelled
                            FROM cash_transactions t JOIN cash_sessions s ON s.id = t.cash_session_id
                            JOIN currencies c ON c.id = s.currency_id JOIN users u ON u.id = t.created_by
                            WHERE s.shop_id = :shop_id AND t.category IS NOT NULL AND t.reverses_id IS NULL";

    /** Sans cash.manage, seulement ses propres caisses. Filtres : category, cash_session_id, date_from, date_to, page, limit */
    public function getAll(array $actor, array $params): array
    {
        $sql = self::SELECT;
        $bind = ['shop_id' => $actor['shop_id']];
        if (!$this->can($actor, 'cash.manage')) {
            $sql .= " AND s.user_id = :user_id";
            $bind['user_id'] = $actor['id'];
        }
        if (isset($params['category'])) {
            $sql .= " AND t.category = :category";
            $bind['category'] = $this->category($params);
        }
        if (isset($params['cash_session_id'])) {
            $sql .= " AND t.cash_session_id = :session_id";
            $bind['session_id'] = $this->requiredId($params, 'cash_session_id');
        }
        [$dates, $dateBind] = $this->period($params, 't.transaction_date');
        return $this->paginate($sql . $dates, "t.id DESC", $bind + $dateBind, $params);
    }

    /** category, amount, currency_id (sinon celle de la boutique), description (obligatoire pour other_in et other_out) */
    public function create(array $actor, array $params): array
    {
        $category = $this->category($params);
        [$type, $label] = self::CATEGORIES[$category];
        $description = $this->only($params, ['description'])['description'] ?? $label
            ?? $this->invalid("Le champ description est obligatoire pour ce type de mouvement");
        $amount = $this->decimal($params, 'amount', 13, 2);
        if ((float) $amount <= 0) {
            $this->invalid("Le montant doit être supérieur à 0");
        }
        $currencyId = isset($params['currency_id']) ? $this->requiredId($params, 'currency_id') : $this->shopCurrencyId($actor);

        return $this->transaction(function () use ($actor, $category, $type, $description, $amount, $currencyId) {
            $sessions = new CashSession();
            $session = $sessions->lockCurrent($actor, $currencyId);
            $reference = (new Sequence())->next((int) $actor['shop_id'], 'MVT');
            $id = $sessions->write($actor, $session, $type, $amount, $description, ['category' => $category, 'reference' => $reference]);
            return ['id' => $id, 'reference' => $reference, 'expected_amount' => $sessions->expected((int) $session['id'])];
        });
    }

    /** Écrit le mouvement inverse dans la même caisse, tant qu'elle est ouverte */
    public function cancel(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $movement = $this->one(self::SELECT . " AND t.id = :id", ['id' => $id, 'shop_id' => $actor['shop_id']]);
        if (!$movement) {
            $this->notFound("Mouvement introuvable");
        }
        $this->transaction(function () use ($actor, $id, $movement) {
            $sessions = new CashSession();
            // Le verrou sur la caisse met en file deux annulations du même mouvement
            $session = $sessions->lock($actor, (int) $movement['cash_session_id']);
            if ($this->one("SELECT id FROM cash_transactions WHERE reverses_id = :id FOR UPDATE", ['id' => $id])) {
                $this->conflict("Ce mouvement est déjà annulé");
            }
            if ($session['status'] !== 'open') {
                $this->conflict("Cette caisse est fermée : son écart a déjà été constaté");
            }
            $type = $movement['transaction_type'] === 'in' ? 'out' : 'in';
            $sessions->write($actor, $session, $type, $movement['amount'], "Annulation de {$movement['reference']}", [
                'category' => $movement['category'], 'reverses_id' => $id
            ]);
        });
    }

    private function category(array $params): string
    {
        $category = $params['category'] ?? null;
        if (!is_string($category) || !isset(self::CATEGORIES[$category])) {
            $this->invalid("Le champ category doit être : " . implode(', ', array_keys(self::CATEGORIES)));
        }
        return $category;
    }
}
