<?php

namespace App\Models;

class Permission extends Model
{
    public function getAll(): array
    {
        return $this->all("SELECT * FROM permissions ORDER BY module, slug");
    }
}
