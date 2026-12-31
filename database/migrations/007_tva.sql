USE duka_app_bd;

-- TVA choisie vente par vente ; le taux et la lecture des prix sont des réglages de la boutique
ALTER TABLE shops
    ADD COLUMN tax_number VARCHAR(100) NULL AFTER address,
    ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 16 AFTER change_tolerance,
    ADD COLUMN prices_include_tax BOOLEAN NOT NULL DEFAULT FALSE AFTER tax_rate;

-- Copie des réglages au moment de la vente ; tax_rate = 0 : vente sans TVA
ALTER TABLE sales
    ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER discount,
    ADD COLUMN tax_included BOOLEAN NOT NULL DEFAULT FALSE AFTER tax_rate;

-- Part de TVA contenue dans total_amount
ALTER TABLE sale_returns
    ADD COLUMN tax_amount DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER total_amount;
