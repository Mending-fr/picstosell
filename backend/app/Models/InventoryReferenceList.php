<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Liste importée à la validation (OR en cours, VR chez les clients) pour proposer des signalements. */
class InventoryReferenceList extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rows' => 'array'];
    }
}
