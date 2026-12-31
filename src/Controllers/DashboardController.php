<?php

namespace App\Controllers;

use App\Models\Dashboard;

class DashboardController extends Controller
{
    public function summary()
    {
        $user = $this->acces('dashboard.read');
        $this->json((new Dashboard())->summary($user, $this->params()));
    }

    public function evolution()
    {
        $user = $this->acces('dashboard.read');
        $this->liste((new Dashboard())->evolution($user, $this->params()));
    }

    public function topProducts()
    {
        $user = $this->acces('dashboard.read');
        $this->liste((new Dashboard())->topProducts($user, $this->params()));
    }

    public function expenses()
    {
        $user = $this->acces('dashboard.read');
        $this->liste((new Dashboard())->expenses($user, $this->params()));
    }
}
