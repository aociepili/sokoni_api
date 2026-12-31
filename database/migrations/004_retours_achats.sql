USE duka_app_bd;

-- Un retour vise une ligne précise de l'achat (quantité dans l'unité de cette ligne),
-- comme sale_return_items.sale_item_id pour les ventes
ALTER TABLE purchase_return_items
    ADD COLUMN purchase_item_id BIGINT UNSIGNED NOT NULL AFTER purchase_return_id,
    ADD CONSTRAINT fk_purchase_return_items_item FOREIGN KEY (purchase_item_id) REFERENCES purchase_items(id);
