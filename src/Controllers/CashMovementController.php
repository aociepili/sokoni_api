<?php

namespace App\Controllers;

use App\Core\ResponseCode;
use App\Models\CashMovement;

class CashMovementController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('cash.use');
        $this->json((new CashMovement())->getAll($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('cash.movement');
        $this->json(['message' => "Mouvement enregistré"] + (new CashMovement())->create($user, $this->params()), ResponseCode::HTTP_CREATED);
    }

    public function cancel()
    {
        $user = $this->acces('cash.movement');
        (new CashMovement())->cancel($user, $this->params());
        $this->json(['message' => "Mouvement annulé"]);
    }
}
