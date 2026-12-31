<?php

namespace App\Models;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Offline;
use App\Core\ResponseCode;
use PDO;
use PDOStatement;
use Throwable;

/** Outils communs à tous les modèles */
abstract class Model
{
    private const LIMIT_MAX = 200;

    protected PDO $conn;

    public function __construct()
    {
        $this->conn = (new Database())->getConnection();
    }

    protected function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    protected function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    protected function one(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    /** Insère les colonnes données et retourne l'id créé */
    protected function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $this->run(
            "INSERT INTO $table (" . implode(', ', $columns) . ") VALUES (:" . implode(', :', $columns) . ")",
            $data
        );
        return (int) $this->conn->lastInsertId();
    }

    protected function updateById(string $table, int $id, array $data): void
    {
        if (!$data) {
            $this->invalid("Aucune donnée à modifier");
        }
        $sets = array_map(fn($column) => "$column = :$column", array_keys($data));
        $this->run("UPDATE $table SET " . implode(', ', $sets) . " WHERE id = :id", $data + ['id' => $id]);
    }

    /** Déjà dans une transaction (synchronisation) : l'action en fait partie, et une erreur annule le tout */
    protected function transaction(callable $action)
    {
        if ($this->conn->inTransaction()) {
            return $action();
        }
        $this->conn->beginTransaction();
        try {
            $result = $action();
            $this->conn->commit();
            return $result;
        } catch (Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }

    /** Garde uniquement les champs autorisés présents ; une valeur vide devient NULL */
    protected function only(array $params, array $fields): array
    {
        $data = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $params)) {
                continue;
            }
            $value = $params[$field];
            if ($value !== null && !is_scalar($value)) {
                $this->invalid("Le champ $field est invalide");
            }
            $value = is_string($value) ? trim($value) : $value;
            $data[$field] = $value === '' ? null : $value;
        }
        return $data;
    }

    protected function required(array $params, array $fields): array
    {
        $data = $this->only($params, $fields);
        foreach ($fields as $field) {
            if (!isset($data[$field])) {
                $this->invalid("Le champ $field est obligatoire");
            }
        }
        return $data;
    }

    protected function requiredId(array $params, string $field = 'id'): int
    {
        $id = filter_var($params[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->invalid("Le champ $field est obligatoire et doit être un identifiant valide");
        }
        return $id;
    }

    /** Ajoute la pagination (page, limit) à une requête et compte le total */
    protected function paginate(string $sql, string $order, array $bind, array $params): array
    {
        $page = isset($params['page']) ? $this->requiredId($params, 'page') : 1;
        $limit = isset($params['limit']) ? min($this->requiredId($params, 'limit'), self::LIMIT_MAX) : 50;
        $offset = min($page - 1, 1000000) * $limit;

        $total = (int) $this->one("SELECT COUNT(*) AS total FROM ($sql) t", $bind)['total'];
        $rows = $this->all("$sql ORDER BY $order LIMIT $limit OFFSET $offset", $bind);
        return ['size' => count($rows), 'total' => $total, 'page' => $page, 'limit' => $limit, 'data' => $rows];
    }

    /** Motif LIKE « contient », sans interpréter % et _ */
    protected function like($search): string
    {
        return '%' . addcslashes((string) $search, '%_\\') . '%';
    }

    /** Retire les prix d'achat des lignes si l'utilisateur n'a pas la permission product.cost */
    protected function hideCosts(array $actor, array $rows): array
    {
        if (in_array('product.cost', $actor['permissions'], true)) {
            return $rows;
        }
        $hidden = array_flip(['purchase_price', 'old_purchase_price', 'new_purchase_price', 'unit_cost']);
        return array_map(fn($row) => array_diff_key($row, $hidden), $rows);
    }

    protected function checkCostAccess(array $actor, array $params): void
    {
        if (isset($params['purchase_price'])) {
            $this->checkPermission($actor, 'product.cost');
        }
    }

    protected function can(array $actor, string $permission): bool
    {
        return in_array($permission, $actor['permissions'], true);
    }

    protected function checkPermission(array $actor, string $permission): void
    {
        if (!$this->can($actor, $permission)) {
            $this->forbidden("Accès refusé : permission $permission requise");
        }
    }

    protected function shopCurrencyId(array $actor): int
    {
        return (int) $this->one("SELECT currency_id FROM shops WHERE id = :id", ['id' => $actor['shop_id']])['currency_id'];
    }

    /** Montant d'une ligne : quantité x prix - remise */
    protected function lineTotal(string $quantity, string $price, string $discount): string
    {
        $total = $this->one(
            "SELECT ROUND(CAST(:quantity AS DECIMAL(15,3)) * CAST(:price AS DECIMAL(15,4)), 2) - CAST(:discount AS DECIMAL(15,2)) AS total",
            ['quantity' => $quantity, 'price' => $price, 'discount' => $discount]
        )['total'];
        if ((float) $total < 0) {
            $this->invalid("La remise d'une ligne dépasse son montant");
        }
        return $total;
    }

    /** Filtre date_from / date_to (AAAA-MM-JJ, jours inclus) sur une colonne date et heure : [sql, valeurs] */
    protected function period(array $params, string $column): array
    {
        $sql = '';
        $bind = [];
        if (isset($params['date_from'])) {
            $sql .= " AND $column >= :date_from";
            $bind['date_from'] = $this->date($params, 'date_from');
        }
        if (isset($params['date_to'])) {
            $sql .= " AND $column < DATE_ADD(:date_to, INTERVAL 1 DAY)";
            $bind['date_to'] = $this->date($params, 'date_to');
        }
        return [$sql, $bind];
    }

    /** Date de l'opération : maintenant, ou sa date réelle si elle a été faite hors connexion */
    protected function now(): string
    {
        return Offline::current()?->date ?? $this->one("SELECT NOW() AS now")['now'];
    }

    /** Date du jour selon la base, comme les colonnes created_at */
    protected function today(): string
    {
        return $this->one("SELECT CURDATE() AS today")['today'];
    }

    protected function date(array $params, string $field): string
    {
        $value = is_string($params[$field]) ? $params[$field] : '';
        $date = \DateTime::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            $this->invalid("Le champ $field doit être une date AAAA-MM-JJ");
        }
        return $value;
    }

    protected function bool(array $params, string $field): int
    {
        $value = filter_var($params[$field], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $value !== null ? (int) $value : $this->invalid("Le champ $field doit être vrai ou faux");
    }

    /** Nombre décimal positif ou nul, en écriture simple (pas de 1e3) : la base arrondirait le surplus */
    protected function decimal(array $params, string $field, int $integers, int $decimals): string
    {
        $value = $params[$field] ?? null;
        $value = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
        if (!preg_match('/^\d{1,' . $integers . '}(\.\d{1,' . $decimals . '})?$/', $value)) {
            $this->invalid("Le champ $field doit être un nombre positif, avec $decimals décimales au maximum");
        }
        return $value;
    }

    /**
     * Règle non respectée : false en ligne, où l'appelant refuse l'opération ;
     * true pour une opération déjà faite hors connexion, où l'écart est seulement signalé.
     */
    protected function tolerate(string $type, string $message, array $local = [], array $server = []): bool
    {
        Offline::current()?->warn($type, $message, $local, $server);
        return Offline::current() !== null;
    }

    protected function uuid(array $params, string $field): ?string
    {
        $value = $this->only($params, [$field])[$field] ?? null;
        if ($value !== null && !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', (string) $value)) {
            $this->invalid("Le champ $field doit être un UUID");
        }
        return $value === null ? null : strtolower($value);
    }

    protected function checkEmail(array $data): void
    {
        if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $this->invalid("Adresse email invalide");
        }
    }

    protected function invalid(string $message): never
    {
        throw new HttpException($message, ResponseCode::HTTP_UNPROCESSABLE_ENTITY);
    }

    protected function notFound(string $message): never
    {
        throw new HttpException($message, ResponseCode::HTTP_NOT_FOUND);
    }

    protected function forbidden(string $message): never
    {
        throw new HttpException($message, ResponseCode::HTTP_FORBIDDEN);
    }

    protected function conflict(string $message): never
    {
        throw new HttpException($message, ResponseCode::HTTP_CONFLICT);
    }
}
