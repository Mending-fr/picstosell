<?php

namespace App\Models;

use App\Services\Access\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Groupe de garages (sociétés, sites) : fixe les activités par défaut de ses garages. */
class Group extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function garages(): HasMany
    {
        return $this->hasMany(Garage::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(InventoryLocation::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'settings' => Settings::groupDefaults($this),
            'garages' => $this->garages()->orderBy('name')->get()->map(fn (Garage $g) => ['id' => $g->id, 'name' => $g->name, 'slug' => $g->slug])->values(),
        ];
    }
}
