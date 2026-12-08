<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lieu d'inventaire d'un garage : le parc, l'atelier, un second parking… */
class InventoryLocation extends Model
{
    protected $guarded = ['id'];

    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}
