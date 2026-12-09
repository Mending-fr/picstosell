<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Services\Access\Permissions;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['super_admin', 'group_admin', 'manager', 'declarant', 'counter', 'photographer'];

    /** Rôles qu'un garage peut donner à son équipe. */
    public const GARAGE_ROLES = ['manager', 'declarant', 'counter', 'photographer'];

    public const ROLE_LABELS = [
        'super_admin' => 'Admin Mending',
        'group_admin' => 'Administrateur du groupe',
        'manager' => 'Gérant',
        'declarant' => 'Responsable atelier / Rent',
        'counter' => 'Compteur',
        'photographer' => 'Photographe',
    ];

    protected $fillable = ['name', 'email', 'password', 'role', 'garage_id', 'group_id', 'permissions', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
        ];
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** Garages supplémentaires auxquels la personne a accès. */
    public function extraGarages(): BelongsToMany
    {
        return $this->belongsToMany(Garage::class)->withTimestamps();
    }

    public function isGroupAdmin(): bool
    {
        return $this->role === 'group_admin' && $this->group_id !== null;
    }

    /** Garages que la personne peut ouvrir. */
    public function accessibleGarages(): Collection
    {
        if ($this->isSuperAdmin()) {
            return Garage::orderBy('name')->get();
        }
        if ($this->isGroupAdmin()) {
            return Garage::where('group_id', $this->group_id)->orderBy('name')->get();
        }
        $ids = $this->extraGarages()->pluck('garages.id')->push($this->garage_id)->filter()->unique();

        return Garage::whereIn('id', $ids)->orderBy('name')->get();
    }

    public function canAccessGarage(Garage $g): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        if ($this->isGroupAdmin()) {
            return $g->group_id === $this->group_id;
        }

        return $g->id === $this->garage_id || $this->extraGarages()->whereKey($g->id)->exists();
    }

    public function hasPerm(string $perm, Garage $garage): bool
    {
        return Permissions::has($this, $garage, $perm);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['super_admin', 'group_admin', 'manager'], true);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'role_label' => self::ROLE_LABELS[$this->role] ?? $this->role,
            'garage_id' => $this->garage_id,
            'group_id' => $this->group_id,
            'permissions' => ['grant' => $this->permissions['grant'] ?? [], 'revoke' => $this->permissions['revoke'] ?? []],
            'granted' => Permissions::granted($this),
            'invited' => $this->last_login_at === null,
        ];
    }
}
