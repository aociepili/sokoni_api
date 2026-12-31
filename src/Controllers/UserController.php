<?php

namespace App\Controllers;

use App\Models\User;

class UserController extends Controller
{
    public function login()
    {
        // Corps JSON uniquement : un mot de passe ne doit pas passer dans l'URL
        $this->json((new User())->login($this->body()));
    }

    public function logout()
    {
        (new User())->logout($this->acces());
        $this->json(['message' => "Déconnexion réussie"]);
    }

    public function me()
    {
        $user = $this->acces();
        $this->json((new User())->getProfile((int) $user['id']));
    }

    public function readAll()
    {
        $this->liste((new User())->getAll($this->acces('user.read')));
    }

    public function readActive()
    {
        $this->liste((new User())->getAll($this->acces('user.read'), true));
    }

    public function readById()
    {
        $user = $this->acces('user.read');
        $this->json((new User())->getById($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('user.create');
        $this->cree("Utilisateur créé avec succès", (new User())->create($user, $this->body()));
    }

    public function update()
    {
        $user = $this->acces('user.update');
        (new User())->update($user, $this->params());
        $this->json(['message' => "Utilisateur modifié"]);
    }

    public function updateProfile()
    {
        $user = $this->acces();
        (new User())->updateProfile($user, $this->body());
        $this->json(['message' => "Informations modifiées"]);
    }

    public function updatePassword()
    {
        $user = $this->acces();
        (new User())->updatePassword($user, $this->body());
        $this->json(['message' => "Mot de passe modifié, veuillez vous reconnecter"]);
    }

    public function delete()
    {
        $user = $this->acces('user.delete');
        (new User())->delete($user, $this->params());
        $this->json(['message' => "Utilisateur supprimé"]);
    }

    public function active()
    {
        $user = $this->acces('user.update');
        (new User())->setActive($user, $this->params(), true);
        $this->json(['message' => "Utilisateur activé"]);
    }

    public function desactive()
    {
        $user = $this->acces('user.update');
        (new User())->setActive($user, $this->params(), false);
        $this->json(['message' => "Utilisateur désactivé"]);
    }

    public function addRole()
    {
        $user = $this->acces('user.update');
        (new User())->addRole($user, $this->params());
        $this->json(['message' => "Rôle ajouté à l'utilisateur"]);
    }

    public function removeRole()
    {
        $user = $this->acces('user.update');
        (new User())->removeRole($user, $this->params());
        $this->json(['message' => "Rôle retiré à l'utilisateur"]);
    }
}
