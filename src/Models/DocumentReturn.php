<?php

namespace App\Models;

/** Règles communes aux retours clients et fournisseurs ; TYPE vaut 'sale' ou 'purchase' */
abstract class DocumentReturn extends Model
{
    protected const TYPE = '';

    /** Montant du document à répartir sur ses lignes (alias p) */
    protected const NET = 'p.subtotal - p.discount';

    /** Lignes retournées, par id de ligne : ['quantity' => ..., 'item' => données reçues] */
    protected function quantities(array $params): array
    {
        $field = static::TYPE . '_item_id';
        $items = $params['items'] ?? null;
        if (!is_array($items) || !$items) {
            $this->invalid("Le champ items est obligatoire ($field, quantity)");
        }
        $quantities = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->invalid("Le champ items est invalide");
            }
            $lineId = $this->requiredId($item, $field);
            if (isset($quantities[$lineId])) {
                $this->invalid("La ligne $lineId est présente deux fois");
            }
            $quantity = $this->decimal($item, 'quantity', 12, 3);
            if ((float) $quantity <= 0) {
                $this->invalid("La quantité doit être supérieure à 0");
            }
            $quantities[$lineId] = ['quantity' => $quantity, 'item' => $item];
        }
        return $quantities;
    }

    /** Lignes du document, dans l'ordre des produits ; le document doit être verrouillé */
    protected function lines(int $documentId, array $quantities): array
    {
        $type = static::TYPE;
        $lines = $this->all("SELECT * FROM {$type}_items WHERE {$type}_id = :id ORDER BY product_id, id", ['id' => $documentId]);
        if (array_diff_key($quantities, array_column($lines, null, 'id'))) {
            $this->notFound("Une des lignes n'appartient pas à ce document");
        }
        return array_filter($lines, fn($line) => isset($quantities[$line['id']]));
    }

    /**
     * Montant d'un retour, remise globale et TVA comprises. Il est calculé en cumulé, pour que plusieurs
     * retours partiels redonnent exactement le montant de la ligne.
     *
     * @return array base_quantity, total, unit (montant pour une unité)
     */
    protected function amounts(int $lineId, string $quantity): array
    {
        $type = static::TYPE;
        $net = static::NET;
        $row = $this->one(
            "SELECT d.returned + d.quantity <= i.quantity AS allowed, d.quantity,
                    ROUND(d.quantity * i.conversion_factor, 3) AS base_quantity,
                    IF(p.subtotal > 0, ROUND(i.total * ($net) * (d.returned + d.quantity) / (p.subtotal * i.quantity), 2), 0) - d.refunded AS total
             FROM {$type}_items i JOIN {$type}s p ON p.id = i.{$type}_id
             JOIN (SELECT CAST(:quantity AS DECIMAL(15,3)) AS quantity, COALESCE(SUM(quantity), 0) AS returned, COALESCE(SUM(total), 0) AS refunded
                   FROM {$type}_return_items WHERE {$type}_item_id = :id) d
             WHERE i.id = :id",
            ['quantity' => $quantity, 'id' => $lineId]
        );
        if (!$row['allowed']) {
            $this->conflict("La quantité retournée dépasse la quantité d'origine (ligne $lineId)");
        }
        $row['unit'] = $this->one(
            "SELECT ROUND(CAST(:total AS DECIMAL(15,2)) / CAST(:quantity AS DECIMAL(15,3)), 4) AS unit",
            ['total' => $row['total'], 'quantity' => $quantity]
        )['unit'];
        return $row;
    }

    /** Total d'un retour. Quand il ne reste plus rien à retourner, la dernière ligne absorbe l'arrondi au centime */
    protected function total(int $returnId, int $documentId): string
    {
        $type = static::TYPE;
        $net = static::NET;
        $rest = $this->one(
            "SELECT IF(p.subtotal > 0, $net, 0) - (SELECT COALESCE(SUM(ri.total), 0) FROM {$type}_return_items ri JOIN {$type}_items i ON i.id = ri.{$type}_item_id WHERE i.{$type}_id = p.id) AS amount,
                    NOT EXISTS (SELECT 1 FROM {$type}_items i WHERE i.{$type}_id = p.id
                                AND i.quantity > (SELECT COALESCE(SUM(ri.quantity), 0) FROM {$type}_return_items ri WHERE ri.{$type}_item_id = i.id)) AS complete
             FROM {$type}s p WHERE p.id = :id",
            ['id' => $documentId]
        );
        if ($rest['complete'] && (float) $rest['amount'] !== 0.0) {
            $this->run(
                "UPDATE {$type}_return_items SET total = total + CAST(:amount AS DECIMAL(15,2)) WHERE {$type}_return_id = :id ORDER BY total DESC LIMIT 1",
                ['amount' => $rest['amount'], 'id' => $returnId]
            );
        }
        return $this->one("SELECT SUM(total) AS total FROM {$type}_return_items WHERE {$type}_return_id = :id", ['id' => $returnId])['total'];
    }
}
