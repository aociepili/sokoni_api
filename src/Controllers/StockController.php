<?php

namespace App\Controllers;

use App\Models\Stock;

class StockController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('stock.read');
        $this->json((new Stock())->getAll($user, $this->params()));
    }

    public function readByProduct()
    {
        $user = $this->acces('stock.read');
        $this->json((new Stock())->getByProduct($user, $this->params()));
    }

    public function movements()
    {
        $user = $this->acces('stock.read');
        $this->json((new Stock())->getMovements($user, $this->params()));
    }

    public function adjust()
    {
        $user = $this->acces('stock.adjust');
        $this->json(['message' => "Stock ajusté"] + (new Stock())->adjust($user, $this->params()));
    }
}
