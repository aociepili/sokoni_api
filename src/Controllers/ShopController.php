<?php

namespace App\Controllers;

use App\Models\Shop;

class ShopController extends Controller
{
    public function readAll()
    {
        $this->acces('shop.manage');
        $this->liste((new Shop())->getAll());
    }

    public function readActive()
    {
        $this->acces('shop.manage');
        $this->liste((new Shop())->getAll(true));
    }

    /** Sans id : la boutique de l'utilisateur connecté */
    public function readById()
    {
        $user = $this->acces();
        $shop = new Shop();
        $this->json($shop->getById($shop->resolveId($user, $this->params())));
    }

    public function create()
    {
        $this->acces('shop.manage');
        $this->cree("Boutique créée avec succès", (new Shop())->create($this->body()));
    }

    public function update()
    {
        $user = $this->acces('shop.update');
        $shop = new Shop();
        $params = $this->params();
        $shop->update($shop->resolveId($user, $params), $params);
        $this->json(['message' => "Boutique modifiée"]);
    }

    public function active()
    {
        $user = $this->acces('shop.manage');
        (new Shop())->setActive($user, $this->params(), true);
        $this->json(['message' => "Boutique activée"]);
    }

    public function desactive()
    {
        $user = $this->acces('shop.manage');
        (new Shop())->setActive($user, $this->params(), false);
        $this->json(['message' => "Boutique désactivée"]);
    }
}
