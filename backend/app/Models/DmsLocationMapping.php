<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** « Lieu » du DMS rattaché à un garage (et à un lieu) de picstosell. */
class DmsLocationMapping extends Model
{
    protected $guarded = ['id'];

    public function toApi(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'garage_id' => $this->target_garage_id, 'location_id' => $this->location_id];
    }
}
