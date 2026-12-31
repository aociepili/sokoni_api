<?php

namespace App\Controllers;

use App\Models\ProductUnit;

class ProductUnitController extends Controller
{
    public function create()
    {
        $user = $this->acces('product.update');
        $this->cree("Conditionnement ajouté", (new ProductUnit())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('product.update');
        (new ProductUnit())->update($user, $this->params());
        $this->json(['message' => "Conditionnement modifié"]);
    }

    public function delete()
    {
        $user = $this->acces('product.update');
        (new ProductUnit())->delete($user, $this->params());
        $this->json(['message' => "Conditionnement supprimé"]);
    }
}
