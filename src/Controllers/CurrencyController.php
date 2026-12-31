<?php

namespace App\Controllers;

use App\Models\Currency;

class CurrencyController extends Controller
{
    public function readAll()
    {
        $this->acces();
        $this->liste((new Currency())->getAll());
    }

    public function readActive()
    {
        $this->acces();
        $this->liste((new Currency())->getAll(true));
    }

    public function create()
    {
        $this->acces('currency.manage');
        $this->cree("Devise créée avec succès", (new Currency())->create($this->params()));
    }

    public function update()
    {
        $this->acces('currency.manage');
        (new Currency())->update($this->params());
        $this->json(['message' => "Devise modifiée"]);
    }

    public function active()
    {
        $this->acces('currency.manage');
        (new Currency())->setActive($this->params(), true);
        $this->json(['message' => "Devise activée"]);
    }

    public function desactive()
    {
        $this->acces('currency.manage');
        (new Currency())->setActive($this->params(), false);
        $this->json(['message' => "Devise désactivée"]);
    }
}
