<?php

namespace App\Controllers;

use App\Core\ResponseCode;
use App\Models\Sale;

class SaleController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('sale.read');
        $this->json((new Sale())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('sale.read');
        $this->json((new Sale())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('sale.create');
        $this->json(['message' => "Vente enregistrée"] + (new Sale())->create($user, $this->body()), ResponseCode::HTTP_CREATED);
    }
}
