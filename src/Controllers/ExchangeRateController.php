<?php

namespace App\Controllers;

use App\Models\ExchangeRate;

class ExchangeRateController extends Controller
{
    public function readAll()
    {
        $this->liste((new ExchangeRate())->getAll($this->acces()));
    }

    public function readCurrent()
    {
        $this->liste((new ExchangeRate())->getCurrent($this->acces()));
    }

    public function create()
    {
        $user = $this->acces('exchange_rate.create');
        $this->cree("Taux de change enregistré", (new ExchangeRate())->create($user, $this->params()));
    }
}
