<?php

namespace App\Controllers;

use App\Models\CashSession;

class CashSessionController extends Controller
{
    public function current()
    {
        $this->liste((new CashSession())->getCurrent($this->acces('cash.use')));
    }

    public function readAll()
    {
        $user = $this->acces('cash.manage');
        $this->json((new CashSession())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('cash.use');
        $this->json((new CashSession())->getById($user, $this->params()));
    }

    public function open()
    {
        $user = $this->acces('cash.use');
        $this->cree("Caisse ouverte", (new CashSession())->open($user, $this->params()));
    }

    public function close()
    {
        $user = $this->acces('cash.use');
        $this->json(['message' => "Caisse fermée"] + (new CashSession())->close($user, $this->params()));
    }
}
