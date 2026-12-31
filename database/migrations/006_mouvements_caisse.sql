USE duka_app_bd;

-- Entrées et sorties de caisse hors paiement (category NULL = mouvement lié à un paiement).
-- reverses_id : mouvement annulé par cette ligne ; il ne peut l'être qu'une fois
ALTER TABLE cash_transactions
    ADD COLUMN category ENUM(
        'contribution', 'withdrawal', 'bank_deposit',
        'bank_withdrawal', 'other_in', 'other_out'
    ) NULL AFTER transaction_type,
    ADD COLUMN reference VARCHAR(100) NULL AFTER category,
    ADD COLUMN reverses_id BIGINT UNSIGNED NULL AFTER reference,
    ADD UNIQUE KEY uq_cash_transaction_reverses (reverses_id),
    ADD CONSTRAINT fk_cash_transactions_reverses FOREIGN KEY (reverses_id) REFERENCES cash_transactions(id);
