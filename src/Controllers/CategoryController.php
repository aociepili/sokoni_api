<?php

namespace App\Controllers;

use App\Models\Category;

class CategoryController extends Controller
{
    public function readAll()
    {
        $this->liste((new Category())->getAll($this->acces('product.read')));
    }

    public function readActive()
    {
        $this->liste((new Category())->getAll($this->acces('product.read'), true));
    }

    public function readById()
    {
        $user = $this->acces('product.read');
        $this->json((new Category())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('category.manage');
        $this->cree("Catégorie créée avec succès", (new Category())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('category.manage');
        (new Category())->update($user, $this->params());
        $this->json(['message' => "Catégorie modifiée"]);
    }

    public function delete()
    {
        $user = $this->acces('category.manage');
        (new Category())->delete($user, $this->params());
        $this->json(['message' => "Catégorie supprimée"]);
    }

    public function active()
    {
        $user = $this->acces('category.manage');
        (new Category())->setActive($user, $this->params(), true);
        $this->json(['message' => "Catégorie activée"]);
    }

    public function desactive()
    {
        $user = $this->acces('category.manage');
        (new Category())->setActive($user, $this->params(), false);
        $this->json(['message' => "Catégorie désactivée"]);
    }
}
