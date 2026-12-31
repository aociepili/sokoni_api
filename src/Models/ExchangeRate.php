<?php

namespace App\Models;

use App\Core\Offline;

/**
 * Taux de change d'une boutique.
 * rate = valeur d'1 unité de la devise dans la devise de référence de la boutique.
 * Exemple, boutique en CDF : 1 USD = 2800 CDF, donc rate = 2800.
 */
class ExchangeRate extends Model
{
    private const SELECT = "SELECT e.id, e.currency_id, c.code, e.rate, e.created_by, e.created_at
                            FROM exchange_rates e JOIN currencies c ON c.id = e.currency_id";

    /** Historique, du plus récent au plus ancien */
    public function getAll(array $actor): array
    {
        return $this->all(self::SELECT . " WHERE e.shop_id = :shop_id ORDER BY e.id DESC", ['shop_id' => $actor['shop_id']]);
    }

    /** Dernier taux de chaque devise */
    public function getCurrent(array $actor): array
    {
        return $this->all(
            self::SELECT . " WHERE e.id IN (SELECT MAX(id) FROM exchange_rates WHERE shop_id = :shop_id GROUP BY currency_id) ORDER BY c.code",
            ['shop_id' => $actor['shop_id']]
        );
    }

    /** Un taux n'est jamais modifié : on en ajoute un nouveau */
    public function create(array $actor, array $params): int
    {
        $currencyId = $this->requiredId($params, 'currency_id');
        (new Currency())->checkActive($currencyId);

        $shop = $this->one("SELECT currency_id FROM shops WHERE id = :id", ['id' => $actor['shop_id']]);
        if ((int) $shop['currency_id'] === $currencyId) {
            $this->invalid("C'est la devise de référence de la boutique : son taux est toujours 1");
        }

        $rate = $this->decimal($params, 'rate', 10, 10);
        if ((float) $rate <= 0) {
            $this->invalid("Le taux doit être supérieur à 0");
        }
        return $this->insert('exchange_rates', [
            'shop_id' => $actor['shop_id'],
            'currency_id' => $currencyId,
            'rate' => $rate,
            'created_by' => $actor['id']
        ]);
    }

    /** Taux à enregistrer sur une vente, un achat, une dépense ou un paiement */
    public function getRate(int $shopId, int $currencyId): string
    {
        $offline = Offline::current();
        if (!$offline) {
            (new Currency())->checkActive($currencyId);
        }
        $shop = $this->one("SELECT currency_id FROM shops WHERE id = :id", ['id' => $shopId]);
        if ($shop && (int) $shop['currency_id'] === $currencyId) {
            return '1';
        }
        if (isset($offline?->rates[$currencyId])) {
            return $this->offlineRate($shopId, $currencyId, $offline->rates[$currencyId]);
        }
        $current = $this->one(
            "SELECT rate FROM exchange_rates WHERE shop_id = :shop_id AND currency_id = :currency_id ORDER BY id DESC LIMIT 1",
            ['shop_id' => $shopId, 'currency_id' => $currencyId]
        );
        return $current['rate'] ?? $this->invalid("Aucun taux de change enregistré pour cette devise");
    }

    /** Taux appliqué par l'appareil : normal s'il a existé dans la boutique, sinon signalé */
    private function offlineRate(int $shopId, int $currencyId, string $rate): string
    {
        if (!$this->one(
            "SELECT id FROM exchange_rates WHERE shop_id = :shop_id AND currency_id = :currency_id AND rate = CAST(:rate AS DECIMAL(20,10)) LIMIT 1",
            ['shop_id' => $shopId, 'currency_id' => $currencyId, 'rate' => $rate]
        )) {
            $this->tolerate('exchange_rate', "Taux de change inconnu de la boutique : $rate", ['currency_id' => $currencyId, 'rate' => $rate]);
        }
        return $rate;
    }
}
