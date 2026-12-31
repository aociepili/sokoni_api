<?php

namespace App\Models;

use App\Core\ErrorHandler;
use App\Core\HttpException;
use App\Core\Offline;
use Throwable;

/**
 * Travail hors connexion. pull() donne à l'appareil de quoi vendre sans réseau, push() enregistre ce qu'il a fait.
 * Chaque opération a un UUID et sa propre transaction : la renvoyer ne la refait pas, et un échec n'arrête pas les autres.
 *
 *   synced    enregistrée
 *   conflict  enregistrée, avec des écarts à vérifier (sync_conflicts)
 *   failed    non enregistrée : l'appareil la garde et la renvoie
 */
class Sync extends Model
{
    // type d'opération => permission
    private const ENTITIES = ['sale' => 'sale.create', 'customer' => 'customer.manage'];
    private const MAX_OPERATIONS = 100;
    private const MAX_AGE = 365 * 86400;
    // Marge pour ne pas manquer une modification en cours d'enregistrement pendant un pull
    private const OVERLAP = 120;

    // ---- Appareil -> serveur ---- //

    /**
     * device_id, device_name, device_type, sent_at (heure de l'appareil à l'envoi),
     * operations : [{id, entity, created_at, data}], dans l'ordre où elles ont été faites.
     */
    public function push(array $actor, array $params): array
    {
        $operations = $params['operations'] ?? null;
        if (!is_array($operations) || !array_is_list($operations) || !$operations) {
            $this->invalid("Le champ operations est obligatoire");
        }
        if (count($operations) > self::MAX_OPERATIONS) {
            $this->invalid("Envoyez " . self::MAX_OPERATIONS . " opérations au maximum à la fois");
        }
        // Corrige l'horloge de l'appareil, qui peut être mal réglée
        $offset = time() - $this->timestamp($params, 'sent_at');
        $deviceId = $this->device($actor, $params);

        $results = array_map(fn($operation) => $this->process($actor, $deviceId, $offset, $operation), $operations);
        $this->run("UPDATE devices SET last_sync_at = NOW() WHERE id = :id", ['id' => $deviceId]);
        return $results;
    }

    private function process(array $actor, string $deviceId, int $offset, $operation): array
    {
        $id = null;
        $record = null;
        try {
            if (!is_array($operation)) {
                $this->invalid("Opération invalide");
            }
            $id = $this->uuid($operation, 'id') ?? $this->invalid("Le champ id est obligatoire");
            $entity = $operation['entity'] ?? null;
            if (!is_string($entity) || !isset(self::ENTITIES[$entity])) {
                $this->invalid("Le champ entity doit être : " . implode(', ', array_keys(self::ENTITIES)));
            }
            if (!is_array($operation['data'] ?? null)) {
                $this->invalid("Le champ data est obligatoire");
            }
            if (isset($operation['user_id']) && (int) $operation['user_id'] !== (int) $actor['id']) {
                $this->forbidden("Cette opération a été faite par un autre utilisateur, qui doit se connecter pour l'envoyer");
            }
            $time = min(time(), $this->timestamp($operation, 'created_at') + $offset);
            if ($time < time() - self::MAX_AGE) {
                $this->invalid("Cette opération date de plus d'un an");
            }
            $record = [
                'id' => $id,
                'shop_id' => $actor['shop_id'],
                'device_id' => $deviceId,
                'user_id' => $actor['id'],
                'operation_type' => 'create',
                'entity_type' => $entity,
                'entity_id' => $id,
                'payload' => json_encode($operation['data'], JSON_UNESCAPED_UNICODE),
                'client_created_at' => $this->one("SELECT FROM_UNIXTIME(:time) AS date", ['time' => $time])['date'],
                'server_received_at' => $this->one("SELECT NOW() AS now")['now']
            ];
            return $this->transaction(fn() => $this->apply($actor, $record, $operation['data']));
        } catch (Throwable $e) {
            [$code, $message] = ErrorHandler::describe($e);
            if (!$e instanceof HttpException) {
                error_log((string) $e);
            }
            if ($record !== null) {
                $this->saveFailure($record, $message);
            }
            return ['id' => $id, 'status' => 'failed', 'code' => $code, 'message' => $message];
        }
    }

    private function apply(array $actor, array $record, array $data): array
    {
        // Met en file les envois d'un même appareil : une opération renvoyée trop tôt attend la première
        $this->one("SELECT id FROM devices WHERE id = :id FOR UPDATE", ['id' => $record['device_id']]);
        $known = $this->one("SELECT shop_id, entity_type, status, server_id FROM sync_operations WHERE id = :id FOR UPDATE", ['id' => $record['id']]);
        if ($known && ((int) $known['shop_id'] !== (int) $actor['shop_id'] || $known['entity_type'] !== $record['entity_type'])) {
            $this->conflict("Cet identifiant est déjà utilisé par une autre opération");
        }
        if ($known && in_array($known['status'], ['synced', 'conflict'], true)) {
            return $this->result($record, $known['status'], (int) $known['server_id']);
        }

        $this->checkPermission($actor, self::ENTITIES[$record['entity_type']]);
        $offline = new Offline($record['device_id'], $record['client_created_at'], $this->rates($data));
        $serverId = $offline->run(fn() => $record['entity_type'] === 'sale'
            ? $this->sale($actor, $record['id'], $data)
            : (new Customer())->create($actor, ['local_operation_id' => $record['id']] + $data));

        $status = $offline->warnings ? 'conflict' : 'synced';
        if ($known) {
            $this->run("DELETE FROM sync_operations WHERE id = :id", ['id' => $record['id']]);
        }
        $this->insert('sync_operations', $record + ['server_id' => $serverId, 'status' => $status]);
        foreach ($offline->warnings as $warning) {
            $this->insert('sync_conflicts', [
                'sync_operation_id' => $record['id'],
                'entity_type' => $record['entity_type'],
                'entity_id' => $record['id'],
                'type' => $warning['type'],
                'message' => $warning['message'],
                'local_data' => json_encode((object) $warning['local'], JSON_UNESCAPED_UNICODE),
                'server_data' => json_encode((object) $warning['server'], JSON_UNESCAPED_UNICODE)
            ]);
        }
        return $this->result($record, $status, $serverId);
    }

    /** customer_local_id : UUID d'un client créé hors connexion, à la place de customer_id */
    private function sale(array $actor, string $id, array $data): int
    {
        $localId = $this->uuid($data, 'customer_local_id');
        if ($localId !== null) {
            $customer = $this->one(
                "SELECT id FROM customers WHERE shop_id = :shop_id AND local_operation_id = :local_id",
                ['shop_id' => $actor['shop_id'], 'local_id' => $localId]
            );
            $data['customer_id'] = $customer['id'] ?? $this->conflict("Le client de cette vente n'est pas encore synchronisé");
        }
        return (int) (new Sale())->create($actor, ['local_operation_id' => $id] + $data)['id'];
    }

    private function result(array $record, string $status, int $serverId): array
    {
        $result = ['id' => $record['id'], 'status' => $status, 'server_id' => $serverId];
        if ($record['entity_type'] === 'sale') {
            $result['reference'] = $this->one("SELECT reference FROM sales WHERE id = :id", ['id' => $serverId])['reference'];
        }
        return $result + ['conflicts' => $this->all(
            "SELECT type, message FROM sync_conflicts WHERE sync_operation_id = :id ORDER BY id",
            ['id' => $record['id']]
        )];
    }

    /** Garde une trace des échecs, sans toucher à une opération déjà enregistrée ou à celle d'une autre boutique */
    private function saveFailure(array $record, string $message): void
    {
        $keep = "shop_id <> VALUES(shop_id) OR status IN ('synced', 'conflict')";
        $this->run(
            "INSERT INTO sync_operations (" . implode(', ', array_keys($record)) . ", status, error_message)
             VALUES (:" . implode(', :', array_keys($record)) . ", 'failed', :message)
             ON DUPLICATE KEY UPDATE payload = IF($keep, payload, VALUES(payload)), error_message = IF($keep, error_message, VALUES(error_message)),
                                     server_received_at = IF($keep, server_received_at, VALUES(server_received_at))",
            $record + ['message' => $message]
        );
    }

    /** rates : [{currency_id, rate}], taux en vigueur sur l'appareil */
    private function rates(array $data): array
    {
        $rates = [];
        foreach (is_array($data['rates'] ?? null) ? $data['rates'] : [] as $row) {
            if (!is_array($row)) {
                $this->invalid("Le champ rates est invalide : [{currency_id, rate}]");
            }
            $rate = $this->decimal($row, 'rate', 10, 10);
            if ((float) $rate <= 0) {
                $this->invalid("Le taux doit être supérieur à 0");
            }
            $rates[$this->requiredId($row, 'currency_id')] = $rate;
        }
        return $rates;
    }

    /** Date ISO 8601 avec fuseau, comme new Date().toISOString() */
    private function timestamp(array $params, string $field): int
    {
        $value = $params[$field] ?? null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/', $value) || strtotime($value) === false) {
            $this->invalid("Le champ $field doit être une date ISO 8601 avec fuseau (ex : 2026-12-28T09:30:00Z)");
        }
        return strtotime($value);
    }

    /** Enregistre l'appareil à son premier contact ; un appareil désactivé est refusé */
    private function device(array $actor, array $params): string
    {
        $id = $this->uuid($params, 'device_id') ?? $this->invalid("Le champ device_id est obligatoire");
        $info = $this->only($params, ['device_name', 'device_type']);
        $this->run(
            "INSERT IGNORE INTO devices (id, shop_id, user_id) VALUES (:id, :shop_id, :user_id)",
            ['id' => $id, 'shop_id' => $actor['shop_id'], 'user_id' => $actor['id']]
        );
        $device = $this->one("SELECT shop_id, is_active FROM devices WHERE id = :id", ['id' => $id]);
        if ((int) $device['shop_id'] !== (int) $actor['shop_id'] || !$device['is_active']) {
            $this->forbidden("Cet appareil n'est pas autorisé");
        }
        $this->run(
            "UPDATE devices SET last_seen_at = NOW(), user_id = :user_id, device_name = COALESCE(:device_name, device_name),
                    device_type = COALESCE(:device_type, device_type) WHERE id = :id",
            $info + ['device_name' => null, 'device_type' => null, 'user_id' => $actor['id'], 'id' => $id]
        );
        return $id;
    }

    // ---- Serveur -> appareil ---- //

    /**
     * Données pour vendre hors connexion. Sans since : tout ; avec since (server_time du pull précédent) :
     * produits et clients modifiés seulement. Le reste est court et toujours complet.
     */
    public function pull(array $actor, array $params): array
    {
        $since = $this->only($params, ['since'])['since'] ?? null;
        if ($since !== null && !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $since)) {
            $this->invalid("Le champ since doit être le server_time reçu au pull précédent");
        }
        $deviceId = $this->device($actor, $params);
        $serverTime = $this->one("SELECT NOW() - INTERVAL " . self::OVERLAP . " SECOND AS time")['time'];

        $data = [
            'server_time' => $serverTime,
            'full' => $since === null,
            'shop' => (new Shop())->getById((int) $actor['shop_id']),
            'currencies' => (new Currency())->getAll(true),
            'exchange_rates' => (new ExchangeRate())->getCurrent($actor),
            'payment_methods' => (new PaymentMethod())->getAll($actor, true),
            'units' => (new Unit())->getAll(),
            'categories' => (new Category())->getAll($actor),
            'cash_sessions' => (new CashSession())->getCurrent($actor),
            'products' => $this->products($actor, $since),
            'customers' => $this->can($actor, 'customer.read') ? $this->customers($actor, $since) : []
        ];
        $this->run("UPDATE devices SET last_sync_at = NOW() WHERE id = :id", ['id' => $deviceId]);
        return $data;
    }

    private function products(array $actor, ?string $since): array
    {
        $bind = ['shop_id' => $actor['shop_id']] + ($since !== null ? ['since' => $since] : []);
        $where = "p.shop_id = :shop_id" . ($since !== null ? " AND (p.updated_at >= :since OR b.updated_at >= :since)" : " AND p.deleted_at IS NULL");
        $from = "FROM products p LEFT JOIN stock_balances b ON b.product_id = p.id AND b.shop_id = p.shop_id";
        $units = [];
        foreach ($this->all(
            "SELECT x.id, x.product_id, x.unit_id, u.name AS unit_name, u.abbreviation, x.conversion_factor, x.selling_price, x.barcode, x.is_default
             FROM product_units x JOIN units u ON u.id = x.unit_id
             WHERE x.product_id IN (SELECT p.id $from WHERE $where) ORDER BY x.conversion_factor",
            $bind
        ) as $unit) {
            $units[$unit['product_id']][] = $unit;
        }
        $products = $this->all(
            "SELECT p.id, p.category_id, p.base_unit_id, p.name, p.sku, p.barcode, p.selling_price, p.min_stock, p.image, p.is_active,
                    p.deleted_at IS NOT NULL AS is_deleted, COALESCE(b.quantity - b.reserved_quantity, 0) AS quantity
             $from WHERE $where ORDER BY p.id",
            $bind
        );
        return array_map(fn($product) => $product + ['units' => $units[$product['id']] ?? []], $products);
    }

    private function customers(array $actor, ?string $since): array
    {
        return $this->all(
            "SELECT k.id, k.local_operation_id, k.name, k.phone, k.credit_limit, k.is_active, k.deleted_at IS NOT NULL AS is_deleted,
                    COALESCE(d.outstanding, 0) AS outstanding
             FROM customers k LEFT JOIN (
                SELECT c.customer_id, SUM(IF(c.balance > 0, ROUND(c.balance * s.exchange_rate, 2), 0)) AS outstanding, MAX(c.updated_at) AS updated_at
                FROM customer_credits c JOIN sales s ON s.id = c.sale_id WHERE c.shop_id = :shop_id GROUP BY c.customer_id
             ) d ON d.customer_id = k.id
             WHERE k.shop_id = :shop_id AND " . ($since !== null ? "(k.updated_at >= :since OR d.updated_at >= :since)" : "k.deleted_at IS NULL") . " ORDER BY k.id",
            ['shop_id' => $actor['shop_id']] + ($since !== null ? ['since' => $since] : [])
        );
    }

    // ---- Suivi par le responsable ---- //

    /** Filtres facultatifs : resolved (0 par défaut), type, page, limit */
    public function getConflicts(array $actor, array $params): array
    {
        $resolved = isset($params['resolved']) && $this->bool($params, 'resolved');
        $sql = "SELECT x.id, x.type, x.message, x.local_data, x.server_data, x.entity_type, o.server_id, s.reference AS sale_reference,
                       o.client_created_at, x.created_at, o.user_id, u.name AS user_name, d.device_name,
                       x.resolution <> 'pending' AS is_resolved, x.resolved_at, r.name AS resolved_by_name
                FROM sync_conflicts x JOIN sync_operations o ON o.id = x.sync_operation_id JOIN users u ON u.id = o.user_id
                JOIN devices d ON d.id = o.device_id LEFT JOIN sales s ON o.entity_type = 'sale' AND s.id = o.server_id
                LEFT JOIN users r ON r.id = x.resolved_by
                WHERE o.shop_id = :shop_id AND x.resolution " . ($resolved ? "<>" : "=") . " 'pending'";
        $bind = ['shop_id' => $actor['shop_id']];
        $type = $this->only($params, ['type'])['type'] ?? null;
        if ($type !== null) {
            $sql .= " AND x.type = :type";
            $bind['type'] = $type;
        }
        $page = $this->paginate($sql, "x.id DESC", $bind, $params);
        $page['data'] = array_map(fn($row) => array_replace($row, [
            'local_data' => json_decode($row['local_data']), 'server_data' => json_decode($row['server_data'])
        ]), $page['data']);
        return $page;
    }

    /** Marque un écart comme vérifié ; la correction se fait avec les outils habituels (stock, retour, crédit) */
    public function resolve(array $actor, array $params): void
    {
        $id = $this->requiredId($params);
        $stmt = $this->run(
            "UPDATE sync_conflicts x JOIN sync_operations o ON o.id = x.sync_operation_id
             SET x.resolution = 'manual', x.resolved_by = :user_id, x.resolved_at = NOW()
             WHERE x.id = :id AND o.shop_id = :shop_id AND x.resolution = 'pending'",
            ['user_id' => $actor['id'], 'id' => $id, 'shop_id' => $actor['shop_id']]
        );
        if ($stmt->rowCount() === 0) {
            $this->notFound("Écart introuvable ou déjà vérifié");
        }
    }

    /** Opérations refusées, encore gardées par leur appareil */
    public function getFailures(array $actor, array $params): array
    {
        $page = $this->paginate(
            "SELECT o.id, o.entity_type, o.error_message, o.payload, o.client_created_at, o.server_received_at, o.user_id, u.name AS user_name, d.device_name
             FROM sync_operations o JOIN users u ON u.id = o.user_id JOIN devices d ON d.id = o.device_id
             WHERE o.shop_id = :shop_id AND o.status = 'failed'",
            "o.server_received_at DESC, o.id",
            ['shop_id' => $actor['shop_id']],
            $params
        );
        $page['data'] = array_map(fn($row) => array_replace($row, ['payload' => json_decode($row['payload'])]), $page['data']);
        return $page;
    }

    public function getDevices(array $actor): array
    {
        return $this->all(
            "SELECT d.id, d.device_name, d.device_type, d.user_id, u.name AS user_name, d.last_sync_at, d.last_seen_at, d.is_active, d.created_at
             FROM devices d JOIN users u ON u.id = d.user_id WHERE d.shop_id = :shop_id ORDER BY d.last_seen_at DESC",
            ['shop_id' => $actor['shop_id']]
        );
    }

    public function setDeviceActive(array $actor, array $params, bool $active): void
    {
        $bind = ['id' => $this->uuid($params, 'id') ?? $this->invalid("Le champ id est obligatoire"), 'shop_id' => $actor['shop_id']];
        if (!$this->one("SELECT id FROM devices WHERE id = :id AND shop_id = :shop_id", $bind)) {
            $this->notFound("Appareil introuvable");
        }
        $this->run("UPDATE devices SET is_active = :active WHERE id = :id AND shop_id = :shop_id", $bind + ['active' => (int) $active]);
    }
}
