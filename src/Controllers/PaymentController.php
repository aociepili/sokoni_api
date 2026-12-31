<?php

namespace App\Controllers;

use App\Core\ResponseCode;
use App\Models\Payment;

class PaymentController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('payment.read');
        $this->json((new Payment())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('payment.read');
        $this->json((new Payment())->getById($user, $this->params()));
    }

    public function payCustomer()
    {
        $user = $this->acces('payment.receive');
        $this->paiement((new Payment())->payCustomer($user, $this->params()));
    }

    public function paySupplier()
    {
        $user = $this->acces('payment.disburse');
        $this->paiement((new Payment())->paySupplier($user, $this->params()));
    }

    public function cancel()
    {
        $user = $this->acces('payment.cancel');
        (new Payment())->cancel($user, $this->params());
        $this->json(['message' => "Paiement annulé"]);
    }

    /** Réponse avec la monnaie à rendre */
    private function paiement(int $id): void
    {
        $this->json(['message' => "Paiement enregistré"] + (new Payment())->withChanges([['id' => $id]])[0], ResponseCode::HTTP_CREATED);
    }
}
