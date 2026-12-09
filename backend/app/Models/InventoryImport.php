<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Fichier de stock déposé pour une campagne : lu, prévisualisé, puis appliqué. */
class InventoryImport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'report' => 'array', 'stock_date' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
