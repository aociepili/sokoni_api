<?php

namespace App\Controllers;

use App\Models\Unit;

class UnitController extends Controller
{
    public function readAll()
    {
        $this->acces();
        $this->liste((new Unit())->getAll());
    }

    public function readActive()
    {
        $this->acces();
        $this->liste((new Unit())->getAll(true));
    }

    public function create()
    {
        $this->acces('unit.manage');
        $this->cree("Unité créée avec succès", (new Unit())->create($this->params()));
    }

    public function update()
    {
        $this->acces('unit.manage');
        (new Unit())->update($this->params());
        $this->json(['message' => "Unité modifiée"]);
    }

    public function active()
    {
        $this->acces('unit.manage');
        (new Unit())->setActive($this->params(), true);
        $this->json(['message' => "Unité activée"]);
    }

    public function desactive()
    {
        $this->acces('unit.manage');
        (new Unit())->setActive($this->params(), false);
        $this->json(['message' => "Unité désactivée"]);
    }
}
