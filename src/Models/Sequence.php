<?php

namespace App\Models;

class Sequence extends Model
{
    /** Référence suivante, ex : INV-000012. À appeler dans la transaction qui crée le document */
    public function next(int $shopId, string $prefix): string
    {
        $this->run(
            "INSERT INTO document_sequences (shop_id, prefix, last_number) VALUES (:shop_id, :prefix, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)",
            ['shop_id' => $shopId, 'prefix' => $prefix]
        );
        return sprintf('%s-%06d', $prefix, $this->conn->lastInsertId());
    }
}
