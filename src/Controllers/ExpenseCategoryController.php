<?php

namespace App\Controllers;

use App\Models\ExpenseCategory;

class ExpenseCategoryController extends Controller
{
    public function readAll()
    {
        $this->liste((new ExpenseCategory())->getAll($this->acces('expense.read')));
    }

    /** Pour saisir une dépense, sans voir les dépenses des autres */
    public function readActive()
    {
        $this->liste((new ExpenseCategory())->getAll($this->acces('expense.create'), true));
    }

    public function create()
    {
        $user = $this->acces('expense_category.manage');
        $this->cree("Catégorie de dépense créée", (new ExpenseCategory())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('expense_category.manage');
        (new ExpenseCategory())->update($user, $this->params());
        $this->json(['message' => "Catégorie de dépense modifiée"]);
    }

    public function active()
    {
        $user = $this->acces('expense_category.manage');
        (new ExpenseCategory())->setActive($user, $this->params(), true);
        $this->json(['message' => "Catégorie de dépense activée"]);
    }

    public function desactive()
    {
        $user = $this->acces('expense_category.manage');
        (new ExpenseCategory())->setActive($user, $this->params(), false);
        $this->json(['message' => "Catégorie de dépense désactivée"]);
    }
}
