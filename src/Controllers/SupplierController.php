<?php

namespace App\Controllers;

use App\Models\Supplier;

class SupplierController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('supplier.read');
        $this->json((new Supplier())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('supplier.read');
        $this->json((new Supplier())->getById($user, $this->params()));
    }

    public function accounts()
    {
        $user = $this->acces('supplier.read');
        $this->json((new Supplier())->getAccounts($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('supplier.manage');
        $this->cree("Fournisseur créé avec succès", (new Supplier())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('supplier.manage');
        (new Supplier())->update($user, $this->params());
        $this->json(['message' => "Fournisseur modifié"]);
    }

    public function delete()
    {
        $user = $this->acces('supplier.manage');
        (new Supplier())->delete($user, $this->params());
        $this->json(['message' => "Fournisseur supprimé"]);
    }

    public function active()
    {
        $user = $this->acces('supplier.manage');
        (new Supplier())->setActive($user, $this->params(), true);
        $this->json(['message' => "Fournisseur activé"]);
    }

    public function desactive()
    {
        $user = $this->acces('supplier.manage');
        (new Supplier())->setActive($user, $this->params(), false);
        $this->json(['message' => "Fournisseur désactivé"]);
    }
}
