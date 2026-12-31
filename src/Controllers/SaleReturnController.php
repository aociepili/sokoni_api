<?php

namespace App\Controllers;

use App\Models\SaleReturn;

class SaleReturnController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('sale.read');
        $this->json((new SaleReturn())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('sale.read');
        $this->json((new SaleReturn())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('sale.return');
        $this->cree("Retour enregistré", (new SaleReturn())->create($user, $this->params()));
    }
}
