<?php

namespace App\Models;

class Shop extends Model
{
    private const FIELDS = ['name', 'code', 'description', 'phone', 'email', 'address', 'tax_number', 'logo', 'timezone'];

    // Tables dont les montants sont exprimés dans la devise de référence de la boutique
    private const TABLES_MONTANTS = [
        'products', 'customers', 'sales', 'purchases', 'expenses', 'payments', 'exchange_rates', 'cash_sessions'
    ];

    public function getAll(bool $activeOnly = false): array
    {
        return $this->all(
            "SELECT s.*, c.code AS currency_code FROM shops s JOIN currencies c ON c.id = s.currency_id"
                . ($activeOnly ? " WHERE s.status = 'active'" : "") . " ORDER BY s.id DESC"
        );
    }

    public function getById(int $id): array
    {
        $shop = $this->one(
            "SELECT s.*, c.code AS currency_code FROM shops s JOIN currencies c ON c.id = s.currency_id WHERE s.id = :id",
            ['id' => $id]
        );
        return $shop ?? $this->notFound("Boutique introuvable");
    }

    /** Boutique demandée ; sans la permission shop.manage, uniquement la sienne */
    public function resolveId(array $actor, array $params): int
    {
        $id = isset($params['id']) ? $this->requiredId($params) : (int) $actor['shop_id'];
        if ($id !== (int) $actor['shop_id'] && !in_array('shop.manage', $actor['permissions'], true)) {
            $this->notFound("Boutique introuvable");
        }
        return $id;
    }

    /** Crée la boutique et son premier administrateur */
    public function create(array $params): int
    {
        $data = $this->required($params, ['name', 'code']) + $this->shopData($params);
        $data['currency_id'] = $this->requiredId($params, 'currency_id');
        (new Currency())->checkActive($data['currency_id']);

        $admin = $params['admin'] ?? null;
        if (!is_array($admin)) {
            $this->invalid("Le champ admin est obligatoire (name, username, password)");
        }
        $this->checkCode($data['code']);

        return $this->transaction(function () use ($data, $admin) {
            $id = $this->insert('shops', $data);
            (new PaymentMethod())->createDefaults($id);
            (new ExpenseCategory())->createDefaults($id);
            (new User())->createInShop($id, (new Role())->getCommonId(Role::ADMIN), $admin);
            return $id;
        });
    }

    public function update(int $id, array $params): void
    {
        $shop = $this->getById($id);
        $data = $this->shopData($params);
        foreach (['name', 'code'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $this->invalid("Le champ $field ne peut pas être vide");
            }
        }
        if (isset($data['code'])) {
            $this->checkCode($data['code'], $id);
        }

        if (isset($params['currency_id'])) {
            $currencyId = $this->requiredId($params, 'currency_id');
            if ($currencyId !== (int) $shop['currency_id']) {
                (new Currency())->checkActive($currencyId);
                $this->checkNoAmounts($id);
            }
            $data['currency_id'] = $currencyId;
        }
        $this->updateById('shops', $id, $data);
    }

    public function setActive(array $actor, array $params, bool $active): void
    {
        $id = $this->requiredId($params);
        $this->getById($id);
        if ($id === (int) $actor['shop_id']) {
            $this->conflict("Vous ne pouvez pas faire cette opération sur votre propre boutique");
        }
        $this->updateById('shops', $id, ['status' => $active ? 'active' : 'inactive']);
    }

    private function shopData(array $params): array
    {
        $data = $this->only($params, self::FIELDS);
        $this->checkEmail($data);
        if (array_key_exists('timezone', $data) && !in_array($data['timezone'], timezone_identifiers_list(), true)) {
            $this->invalid("Fuseau horaire invalide (ex : Africa/Kinshasa)");
        }
        if (isset($params['change_tolerance'])) {
            $data['change_tolerance'] = $this->decimal($params, 'change_tolerance', 13, 2);
        }
        if (isset($params['tax_rate'])) {
            $data['tax_rate'] = $this->decimal($params, 'tax_rate', 2, 2);
        }
        if (isset($params['prices_include_tax'])) {
            $data['prices_include_tax'] = $this->bool($params, 'prices_include_tax');
        }
        return $data;
    }

    private function checkCode(string $code, int $exceptId = 0): void
    {
        if ($this->one("SELECT id FROM shops WHERE code = :code AND id <> :id", ['code' => $code, 'id' => $exceptId])) {
            $this->conflict("Ce code de boutique existe déjà");
        }
    }

    /** Changer de devise de référence fausserait tous les montants déjà enregistrés */
    private function checkNoAmounts(int $id): void
    {
        foreach (self::TABLES_MONTANTS as $table) {
            if ($this->one("SELECT id FROM $table WHERE shop_id = :id LIMIT 1", ['id' => $id])) {
                $this->conflict("La devise ne peut plus changer : la boutique a déjà des données chiffrées ($table)");
            }
        }
    }
}
