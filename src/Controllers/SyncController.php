<?php

namespace App\Controllers;

use App\Models\Sync;

class SyncController extends Controller
{
    public function pull()
    {
        $user = $this->acces('sale.create', 'product.read');
        $this->json((new Sync())->pull($user, $this->params()));
    }

    /** Répond toujours 200 : le résultat de chaque opération est dans data */
    public function push()
    {
        $user = $this->acces();
        $this->liste((new Sync())->push($user, $this->body()));
    }

    public function conflicts()
    {
        $user = $this->acces('sync.manage');
        $this->json((new Sync())->getConflicts($user, $this->params()));
    }

    public function resolve()
    {
        $user = $this->acces('sync.manage');
        (new Sync())->resolve($user, $this->params());
        $this->json(['message' => "Écart vérifié"]);
    }

    public function failures()
    {
        $user = $this->acces('sync.manage');
        $this->json((new Sync())->getFailures($user, $this->params()));
    }

    public function devices()
    {
        $this->liste((new Sync())->getDevices($this->acces('sync.manage')));
    }

    public function activeDevice()
    {
        $user = $this->acces('sync.manage');
        (new Sync())->setDeviceActive($user, $this->params(), true);
        $this->json(['message' => "Appareil activé"]);
    }

    public function desactiveDevice()
    {
        $user = $this->acces('sync.manage');
        (new Sync())->setDeviceActive($user, $this->params(), false);
        $this->json(['message' => "Appareil désactivé"]);
    }
}
