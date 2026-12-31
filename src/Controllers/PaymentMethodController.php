<?php

namespace App\Controllers;

use App\Models\PaymentMethod;

class PaymentMethodController extends Controller
{
    public function readAll()
    {
        $this->liste((new PaymentMethod())->getAll($this->acces()));
    }

    public function readActive()
    {
        $this->liste((new PaymentMethod())->getAll($this->acces(), true));
    }

    public function create()
    {
        $user = $this->acces('payment_method.manage');
        $this->cree("Mode de paiement créé", (new PaymentMethod())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('payment_method.manage');
        (new PaymentMethod())->update($user, $this->params());
        $this->json(['message' => "Mode de paiement modifié"]);
    }

    public function active()
    {
        $user = $this->acces('payment_method.manage');
        (new PaymentMethod())->setActive($user, $this->params(), true);
        $this->json(['message' => "Mode de paiement activé"]);
    }

    public function desactive()
    {
        $user = $this->acces('payment_method.manage');
        (new PaymentMethod())->setActive($user, $this->params(), false);
        $this->json(['message' => "Mode de paiement désactivé"]);
    }
}
