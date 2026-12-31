<?php

namespace App\Controllers;

use App\Models\Purchase;

class PurchaseController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('purchase.read', 'product.cost');
        $this->json((new Purchase())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('purchase.read', 'product.cost');
        $this->json((new Purchase())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('purchase.create', 'product.cost');
        $this->cree("Achat créé avec succès", (new Purchase())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('purchase.create', 'product.cost');
        (new Purchase())->update($user, $this->params());
        $this->json(['message' => "Achat modifié"]);
    }

    public function order()
    {
        $user = $this->acces('purchase.create', 'product.cost');
        (new Purchase())->order($user, $this->params());
        $this->json(['message' => "Achat commandé"]);
    }

    public function receive()
    {
        $user = $this->acces('purchase.receive', 'product.cost');
        (new Purchase())->receive($user, $this->params());
        $this->json(['message' => "Achat reçu, stock mis à jour"]);
    }

    public function cancel()
    {
        $user = $this->acces('purchase.create', 'product.cost');
        (new Purchase())->cancel($user, $this->params());
        $this->json(['message' => "Achat annulé"]);
    }
}
