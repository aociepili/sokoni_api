USE duka_app_bd;

-- Dernier numéro attribué par boutique et par type de document (INV, VTE, ACH...)
CREATE TABLE document_sequences (
    shop_id BIGINT UNSIGNED NOT NULL,
    prefix VARCHAR(10) NOT NULL,
    last_number BIGINT UNSIGNED NOT NULL,

    PRIMARY KEY (shop_id, prefix),
    FOREIGN KEY (shop_id) REFERENCES shops(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
