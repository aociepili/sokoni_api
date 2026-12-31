<?php

namespace App\Controllers;

use App\Models\Customer;

class CustomerController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('customer.read');
        $this->json((new Customer())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('customer.read');
        $this->json((new Customer())->getById($user, $this->params()));
    }

    public function credits()
    {
        $user = $this->acces('customer.read');
        $this->json((new Customer())->getCredits($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('customer.manage');
        $this->cree("Client créé avec succès", (new Customer())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('customer.manage');
        (new Customer())->update($user, $this->params());
        $this->json(['message' => "Client modifié"]);
    }

    public function setCreditLimit()
    {
        $user = $this->acces('customer.credit');
        (new Customer())->setCreditLimit($user, $this->params());
        $this->json(['message' => "Limite de crédit modifiée"]);
    }

    public function delete()
    {
        $user = $this->acces('customer.manage');
        (new Customer())->delete($user, $this->params());
        $this->json(['message' => "Client supprimé"]);
    }

    public function active()
    {
        $user = $this->acces('customer.manage');
        (new Customer())->setActive($user, $this->params(), true);
        $this->json(['message' => "Client activé"]);
    }

    public function desactive()
    {
        $user = $this->acces('customer.manage');
        (new Customer())->setActive($user, $this->params(), false);
        $this->json(['message' => "Client désactivé"]);
    }
}
