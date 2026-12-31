<?php

namespace App\Controllers;

use App\Models\Permission;

class PermissionController extends Controller
{
    public function readAll()
    {
        $this->acces('role.read');
        $this->liste((new Permission())->getAll());
    }
}
