<?php

namespace App\Controllers;

use App\Models\Role;

class RoleController extends Controller
{
    public function readAll()
    {
        $this->liste((new Role())->getAll($this->acces('role.read')));
    }

    public function readById()
    {
        $user = $this->acces('role.read');
        $this->json((new Role())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('role.manage');
        $this->cree("Rôle créé avec succès", (new Role())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('role.manage');
        (new Role())->update($user, $this->params());
        $this->json(['message' => "Rôle modifié"]);
    }

    public function delete()
    {
        $user = $this->acces('role.manage');
        (new Role())->delete($user, $this->params());
        $this->json(['message' => "Rôle supprimé"]);
    }

    public function addPermission()
    {
        $user = $this->acces('role.manage');
        (new Role())->addPermission($user, $this->params());
        $this->json(['message' => "Permission ajoutée au rôle"]);
    }

    public function removePermission()
    {
        $user = $this->acces('role.manage');
        (new Role())->removePermission($user, $this->params());
        $this->json(['message' => "Permission retirée du rôle"]);
    }
}
