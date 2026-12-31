<?php

namespace App\Controllers;

use App\Models\PurchaseReturn;

class PurchaseReturnController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('purchase.read', 'product.cost');
        $this->json((new PurchaseReturn())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('purchase.read', 'product.cost');
        $this->json((new PurchaseReturn())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('purchase.return', 'product.cost');
        $this->cree("Retour enregistré, stock mis à jour", (new PurchaseReturn())->create($user, $this->params()));
    }
}
