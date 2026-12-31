-- Devises : exchange_rate = valeur d'1 unité de la devise du document
-- dans la devise de référence de la boutique (shops.currency_id).
-- Les colonnes base_* sont calculées par le serveur dans cette devise de référence.

USE duka_app_bd;

ALTER TABLE sales
    ADD COLUMN currency_id BIGINT UNSIGNED NOT NULL AFTER customer_id,
    ADD COLUMN exchange_rate DECIMAL(20,10) NOT NULL DEFAULT 1 AFTER currency_id,
    ADD COLUMN base_total_amount DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(total_amount * exchange_rate, 2)) STORED AFTER total_amount,
    ADD CONSTRAINT fk_sales_currency FOREIGN KEY (currency_id) REFERENCES currencies(id),
    ADD CONSTRAINT chk_sales_rate CHECK (exchange_rate > 0);

ALTER TABLE purchases
    ADD COLUMN currency_id BIGINT UNSIGNED NOT NULL AFTER supplier_id,
    ADD COLUMN exchange_rate DECIMAL(20,10) NOT NULL DEFAULT 1 AFTER currency_id,
    ADD COLUMN base_total_amount DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(total_amount * exchange_rate, 2)) STORED AFTER total_amount,
    ADD CONSTRAINT fk_purchases_currency FOREIGN KEY (currency_id) REFERENCES currencies(id),
    ADD CONSTRAINT chk_purchases_rate CHECK (exchange_rate > 0);

ALTER TABLE expenses
    ADD COLUMN currency_id BIGINT UNSIGNED NOT NULL AFTER payment_id,
    ADD COLUMN exchange_rate DECIMAL(20,10) NOT NULL DEFAULT 1 AFTER currency_id,
    ADD COLUMN base_amount DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(amount * exchange_rate, 2)) STORED AFTER amount,
    ADD CONSTRAINT fk_expenses_currency FOREIGN KEY (currency_id) REFERENCES currencies(id),
    ADD CONSTRAINT chk_expenses_rate CHECK (exchange_rate > 0);

-- 6 décimales ne suffisent pas pour CDF -> USD (0,000357...)
ALTER TABLE payments
    MODIFY COLUMN exchange_rate DECIMAL(20,10) NOT NULL DEFAULT 1,
    ADD COLUMN base_amount DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(amount * exchange_rate, 2)) STORED AFTER exchange_rate,
    ADD CONSTRAINT chk_payments_rate CHECK (exchange_rate > 0);

-- Une session de caisse compte une seule devise
ALTER TABLE cash_sessions
    ADD COLUMN currency_id BIGINT UNSIGNED NOT NULL AFTER user_id,
    ADD CONSTRAINT fk_cash_sessions_currency FOREIGN KEY (currency_id) REFERENCES currencies(id);

-- Connexion : username unique dans toute l'application
ALTER TABLE users
    DROP INDEX uq_shop_username,
    ADD UNIQUE KEY uq_username (username);

-- Historique des taux de change par boutique
CREATE TABLE exchange_rates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency_id BIGINT UNSIGNED NOT NULL,
    rate DECIMAL(20,10) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (shop_id) REFERENCES shops(id),
    FOREIGN KEY (currency_id) REFERENCES currencies(id),
    FOREIGN KEY (created_by) REFERENCES users(id),

    INDEX idx_rate_current (shop_id, currency_id, id),
    CONSTRAINT chk_rate_positive CHECK (rate > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tokens déconnectés avant leur expiration
CREATE TABLE revoked_tokens (
    jti CHAR(32) PRIMARY KEY,
    expires_at DATETIME NOT NULL,

    INDEX idx_revoked_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
