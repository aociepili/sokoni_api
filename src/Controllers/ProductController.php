<?php

namespace App\Controllers;

use App\Models\Product;

class ProductController extends Controller
{
    public function readAll()
    {
        $user = $this->acces('product.read');
        $this->json((new Product())->getAll($user, $this->params()));
    }

    public function readById()
    {
        $user = $this->acces('product.read');
        $this->json((new Product())->getById($user, $this->params()));
    }

    public function readByBarcode()
    {
        $user = $this->acces('product.read');
        $this->json((new Product())->getByBarcode($user, $this->params()));
    }

    public function priceHistory()
    {
        $user = $this->acces('product.read');
        $this->liste((new Product())->getPriceHistory($user, $this->params()));
    }

    public function create()
    {
        $user = $this->acces('product.create');
        $this->cree("Produit créé avec succès", (new Product())->create($user, $this->params()));
    }

    public function update()
    {
        $user = $this->acces('product.update');
        (new Product())->update($user, $this->params());
        $this->json(['message' => "Produit modifié"]);
    }

    /** Formulaire multipart/form-data : id et image */
    public function uploadImage()
    {
        $user = $this->acces('product.update');
        $image = (new Product())->setImage($user, array_merge($_GET, $_POST), $_FILES['image'] ?? []);
        $this->json(['message' => "Photo enregistrée", 'image' => $image]);
    }

    public function deleteImage()
    {
        $user = $this->acces('product.update');
        (new Product())->setImage($user, $this->params(), null);
        $this->json(['message' => "Photo supprimée"]);
    }

    public function delete()
    {
        $user = $this->acces('product.delete');
        (new Product())->delete($user, $this->params());
        $this->json(['message' => "Produit supprimé"]);
    }

    public function restore()
    {
        $user = $this->acces('product.delete');
        (new Product())->restore($user, $this->params());
        $this->json(['message' => "Produit restauré"]);
    }

    public function active()
    {
        $user = $this->acces('product.update');
        (new Product())->setActive($user, $this->params(), true);
        $this->json(['message' => "Produit activé"]);
    }

    public function desactive()
    {
        $user = $this->acces('product.update');
        (new Product())->setActive($user, $this->params(), false);
        $this->json(['message' => "Produit désactivé"]);
    }
}
