<?php

namespace App\Controllers;

use App\Models\Expense;

class ExpenseController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('expense.read');
        $this->json((new Expense())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('expense.read');
        $this->json((new Expense())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('expense.create');
        $this->cree("Dépense enregistrée", (new Expense())->create($user, $this->params()));
    }

    public function pay()
    {
        $user = $this->acces('expense.create');
        (new Expense())->pay($user, $this->params());
        $this->json(['message' => "Dépense payée"]);
    }

    public function cancel()
    {
        $user = $this->acces('expense.cancel');
        (new Expense())->cancel($user, $this->params());
        $this->json(['message' => "Dépense annulée"]);
    }
}
