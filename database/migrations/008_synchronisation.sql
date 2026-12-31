USE duka_app_bd;

-- UUID donné par l'appareil à un client créé hors connexion : ses ventes le désignent ainsi
ALTER TABLE customers
    ADD COLUMN local_operation_id CHAR(36) NULL AFTER notes,
    ADD UNIQUE KEY uq_customer_local_operation (shop_id, local_operation_id);

-- Élément créé sur le serveur par l'opération
ALTER TABLE sync_operations
    ADD COLUMN server_id BIGINT UNSIGNED NULL AFTER entity_id;

-- Règle qui aurait refusé l'opération en ligne : stock, price, credit_limit...
ALTER TABLE sync_conflicts
    ADD COLUMN type VARCHAR(50) NOT NULL AFTER entity_id,
    ADD COLUMN message TEXT NOT NULL AFTER type;
