<?php

namespace App\Controllers;

use App\Models\StockCount;

class StockCountController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('stock.read');
        $this->json((new StockCount())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('stock.read');
        $this->json((new StockCount())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('stock.count');
        $this->cree("Inventaire créé", (new StockCount())->create($user, $this->params()));
    }

    public function saveItems()
    {
        $user = $this->acces('stock.count');
        (new StockCount())->saveItems($user, $this->params());
        $this->json(['message' => "Comptage enregistré"]);
    }

    public function removeItem()
    {
        $user = $this->acces('stock.count');
        (new StockCount())->removeItem($user, $this->params());
        $this->json(['message' => "Produit retiré de l'inventaire"]);
    }

    public function validate()
    {
        $user = $this->acces('stock.validate');
        $adjusted = (new StockCount())->validate($user, $this->params());
        $this->json(['message' => "Inventaire validé", 'adjusted' => $adjusted]);
    }

    public function cancel()
    {
        $user = $this->acces('stock.validate');
        (new StockCount())->cancel($user, $this->params());
        $this->json(['message' => "Inventaire annulé"]);
    }
}
