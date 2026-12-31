USE duka_app_bd;

-- Écart accepté entre la monnaie due et la monnaie rendue, dans la devise de référence (0 = monnaie exacte)
ALTER TABLE shops
    ADD COLUMN change_tolerance DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER currency_id;

-- payments.amount est la somme remise ; change_gap est la monnaie due mais non rendue
-- (devise de référence ; négatif : on a rendu un peu trop)
ALTER TABLE payments
    ADD COLUMN change_gap DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER base_amount;

-- Monnaie rendue sur un paiement en espèces, dans une ou plusieurs devises
CREATE TABLE payment_changes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id BIGINT UNSIGNED NOT NULL,
    currency_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    exchange_rate DECIMAL(20,10) NOT NULL DEFAULT 1,
    base_amount DECIMAL(15,2) GENERATED ALWAYS AS (ROUND(amount * exchange_rate, 2)) STORED,

    CONSTRAINT chk_payment_changes_rate CHECK (exchange_rate > 0),
    CONSTRAINT fk_payment_changes_payment FOREIGN KEY (payment_id) REFERENCES payments(id),
    CONSTRAINT fk_payment_changes_currency FOREIGN KEY (currency_id) REFERENCES currencies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
