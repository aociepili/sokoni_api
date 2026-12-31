-- La référence d'un retour est unique par boutique, comme celle des ventes et des achats

USE duka_app_bd;

ALTER TABLE sale_returns
    ADD COLUMN shop_id BIGINT UNSIGNED NOT NULL AFTER id,
    DROP INDEX reference,
    ADD UNIQUE KEY uq_sale_return_reference (shop_id, reference),
    ADD CONSTRAINT fk_sale_returns_shop FOREIGN KEY (shop_id) REFERENCES shops(id);

ALTER TABLE purchase_returns
    ADD COLUMN shop_id BIGINT UNSIGNED NOT NULL AFTER id,
    DROP INDEX reference,
    ADD UNIQUE KEY uq_purchase_return_reference (shop_id, reference),
    ADD CONSTRAINT fk_purchase_returns_shop FOREIGN KEY (shop_id) REFERENCES shops(id);

-- Recherche rapide au scan d'un conditionnement
ALTER TABLE product_units
    ADD INDEX idx_product_units_barcode (barcode);
