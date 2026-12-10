<?php

namespace App\Http\Controllers\Api;

use App\Models\ActivityLog;
use App\Models\InventoryRead;
use App\Models\Vehicle;
use App\Models\VehicleRemark;
use App\Services\Vehicle\Vin;
use App\Support\Activity;
use App\Services\Vehicle\Emissions;
use App\Services\DescriptionWriter;
use App\Services\Plate\PlateLookupService;
use App\Services\Imaging;
use App\Support\Badges;
use App\Support\Media;
use App\Services\Vehicle\Sightings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use ZipArchive;

class VehicleController extends Controller
{
    public function index(Request $request)
    {
        $q = $this->garage()->vehicles()->withCount(['leads', 'photos', 'photos as exterior_photos_count' => fn ($q) => $q->where('kind', 'exterior')])->with(['photos', 'renders.photo'])->latest();
        // Où : dans le showroom, hors showroom (inventaire seul) ou tous.
        $showroom = $request->query('showroom');
        if ($showroom === 'yes') {
            $q->where('in_showroom', true);
        } elseif ($showroom === 'no') {
            $q->where('in_showroom', false);
        }
        $types = $this->garage()->vehicleTypes();
        if ($t = $request->query('type')) {
            $q->whereIn('type', array_intersect(explode(',', $t), $types));
        } else {
            $q->whereIn('type', $types);
        }
        if ($src = $request->query('source')) {
            $q->where('source', $src);
        }
        if ($request->query('seen') === 'never') {
            $q->whereNotExists(fn ($w) => $w->selectRaw('1')->from('inventory_reads')->whereColumn('inventory_reads.vehicle_id', 'vehicles.id'));
        }
        if ($s = $request->query('status')) {
            $s === 'to_photograph' ? $q->whereIn('status', ['to_photograph', 'processing']) : $q->where('status', $s);
        }
        if ($term = trim((string) $request->query('q'))) {
            $plate = preg_replace('/[^A-Z0-9]/', '', strtoupper($term));
            $q->where(function ($w) use ($term, $plate) {
                $like = '%'.mb_strtolower($term).'%';
                $w->whereRaw('lower(make) like ?', [$like])->orWhereRaw('lower(model) like ?', [$like]);
                if ($plate !== '') {
                    $w->orWhereRaw("replace(plate, '-', '') like ?", ["%{$plate}%"])->orWhereRaw('upper(vin) like ?', ["%{$plate}%"])->orWhere('dms_dossier', $term);
                }
            });
        }

        return ['data' => $q->limit(500)->get()->map->toApi()->values()];
    }

    public function lookup(string $plate, PlateLookupService $service)
    {
        try {
            $r = $service->lookup($plate, $this->garage());
        } catch (\Throwable $e) {
            report($e);

            // Le service est indisponible : on laisse saisir à la main plutôt que de bloquer.
            return ['found' => false, 'plate' => Vehicle::normalizePlate($plate), 'data' => (object) [], 'message' => 'La recherche par plaque ne répond pas. Remplissez les informations à la main.'];
        }

        return ['found' => $r['found'], 'plate' => Vehicle::normalizePlate($plate), 'data' => (object) $r['data'], 'demo' => $r['demo'] ?? false];
    }

    /** Aide au prix : fourchette à partir d'annonces comparables (Claude + recherche web) et d'Auto-ways. */
    public function priceAdvice(Request $request, \App\Services\Pricing\PriceAdvisor $advisor)
    {
        $car = $request->validate([
            'plate' => 'nullable|string|max:20',
            'make' => 'required|string|max:80',
            'model' => 'required|string|max:80',
            'version' => 'nullable|string|max:120',
            'first_registration' => 'nullable|string|max:10',
            'mileage' => 'nullable|integer|min:0|max:2000000',
            'fuel' => 'nullable|string|max:30',
            'gearbox' => 'nullable|string|max:20',
            'power_hp' => 'nullable|integer|min:0|max:2000',
            'color' => 'nullable|string|max:60',
        ]);
        set_time_limit(170);

        return $advisor->advise($car, $this->garage());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, creating: true);
        $g = $this->garage();
        $data['plate'] = Vehicle::normalizePlate($data['plate'] ?? null);
        $data['vin'] = isset($data['vin']) && $data['vin'] !== '' ? (Vin::normalize($data['vin']) ?? strtoupper(trim($data['vin']))) : null;
        abort_if(! $data['plate'] && ! $data['vin'], 422, 'Indiquez la plaque ou le VIN.');
        $types = $g->vehicleTypes();
        $data['type'] ??= in_array('VO', $types, true) ? 'VO' : ($types[0] ?? 'VO');
        abort_unless(in_array($data['type'], $types, true), 422, "Ce type de véhicule n'est pas activé pour ce garage.");
        $data['in_showroom'] = (bool) ($data['in_showroom'] ?? true);
        if ($existing = $this->findExisting($data['vin'], $data['plate'])) {
            return response()->json(['message' => 'Ce véhicule existe déjà dans ce garage.', 'vehicle_id' => $existing->id], 422);
        }
        // Garantie habituelle du garage, modifiable ensuite sur la fiche.
        $data['warranty'] ??= $g->setting('default_warranty');
        $vehicle = $g->vehicles()->create($data + ['status' => $data['in_showroom'] ? 'to_photograph' : 'stock']);
        Activity::log('vehicle.created', $vehicle, ['plate' => $vehicle->plate, 'vin' => $vehicle->vin, 'type' => $vehicle->type, 'in_showroom' => $vehicle->in_showroom]);

        return response()->json($vehicle->fresh()->toApi(true), 201);
    }

    /** Véhicule déjà enregistré dans le garage avec ce VIN (ou, à défaut, cette plaque), hors archivés. */
    private function findExisting(?string $vin, ?string $plate, ?int $ignore = null): ?Vehicle
    {
        $q = $this->garage()->vehicles()->where('status', '!=', 'archived')->when($ignore, fn ($w) => $w->whereKeyNot($ignore));
        if ($vin) {
            if ($v = (clone $q)->whereRaw('upper(vin) = ?', [$vin])->first()) {
                return $v;
            }
        }

        return $plate ? (clone $q)->where('plate', $plate)->first() : null;
    }

    /** Change le type (VN, VO, VR, VD) : droit propre à chaque personne, toujours journalisé. */
    public function type(Request $request, int $id)
    {
        $v = $this->vehicle($id);
        $data = $request->validate(['type' => ['required', Rule::in($this->garage()->vehicleTypes())]], ['type.in' => "Ce type de véhicule n'est pas activé pour ce garage."]);
        if ($data['type'] !== $v->type) {
            Activity::log('vehicle.type_changed', $v, ['from' => $v->type, 'to' => $data['type']]);
            $v->update(['type' => $data['type']]);
        }

        return $v->fresh()->toApi(true);
    }

    /** Ajoute au showroom (circuit photo, publication) ou en retire. */
    public function showroom(Request $request, int $id)
    {
        $v = $this->vehicle($id);
        $in = $request->validate(['in_showroom' => 'required|boolean'])['in_showroom'];
        if ($in && ! $v->in_showroom) {
            $v->update(['in_showroom' => true, 'status' => in_array($v->status, ['sold', 'archived'], true) ? $v->status : 'to_photograph']);
            $v->refreshStatus();
            Activity::log('vehicle.showroom_added', $v);
        } elseif (! $in && $v->in_showroom) {
            $v->update(['in_showroom' => false, 'published_at' => null, 'status' => in_array($v->status, ['sold', 'archived'], true) ? $v->status : 'stock']);
            Activity::log('vehicle.showroom_removed', $v);
        }

        return $v->fresh()->toApi(true);
    }

    /** Historique du véhicule : journal et lectures d'inventaire. */
    public function timeline(int $id)
    {
        $v = $this->vehicle($id);

        return [
            'activity' => ActivityLog::where('subject_type', 'Vehicle')->where('subject_id', $v->id)->with('user')->latest('id')->limit(200)->get()->map->toApi()->values(),
            'reads' => InventoryRead::where('vehicle_id', $v->id)->with('user', 'garage', 'location', 'zone', 'inventory')->latest('read_at')->limit(200)->get()->map->toApi()->values(),
        ];
    }

    public function show(int $id)
    {
        $v = $this->vehicle($id);
        // Dernière position connue sur le parking, notée pendant un inventaire.
        $seen = Sightings::all($v->garage_id, $v->id)->last();

        $remarks = VehicleRemark::where('vehicle_id', $v->id)->with('vehicle', 'user', 'garage', 'location', 'zone', 'campaign')->orderByDesc('noted_at')->limit(30)->get();

        return $v->toApi(true) + [
            'last_seen' => $seen ? ['at' => $seen->at->toIso8601String(), 'lat' => $seen->lat, 'lng' => $seen->lng, 'location' => $seen->location] : null,
            // État noté pendant les inventaires (pare-brise cassé, pneu crevé…), le plus récent d'abord.
            'remarks' => $remarks->map->toApi()->values(),
        ];
    }

    public function update(Request $request, int $id)
    {
        $v = $this->vehicle($id);
        $data = $this->validated($request, creating: false);
        unset($data['type'], $data['in_showroom']);
        if (array_key_exists('plate', $data)) {
            $data['plate'] = Vehicle::normalizePlate($data['plate']);
        }
        if (array_key_exists('vin', $data)) {
            $data['vin'] = $data['vin'] ? (Vin::normalize($data['vin']) ?? strtoupper(trim($data['vin']))) : null;
        }
        $plate = array_key_exists('plate', $data) ? $data['plate'] : $v->plate;
        $vin = array_key_exists('vin', $data) ? $data['vin'] : $v->vin;
        abort_if(! $plate && ! $vin, 422, 'Le véhicule doit garder une plaque ou un VIN.');
        if ($this->findExisting(array_key_exists('vin', $data) ? $vin : null, array_key_exists('plate', $data) ? $plate : null, $v->id)) {
            abort(422, 'Un autre véhicule du garage a déjà cette plaque ou ce VIN.');
        }
        $before = $v->only(array_keys($data));
        $v->update($data);
        if ($changes = Activity::diff($before, $v->only(array_keys($data)))) {
            Activity::log('vehicle.updated', $v, ['changes' => $changes]);
        }

        return $v->fresh()->toApi(true);
    }

    public function destroy(int $id)
    {
        $v = $this->vehicle($id);
        Activity::log('vehicle.deleted', $v, ['plate' => $v->plate, 'vin' => $v->vin]);
        $v->delete();

        return response()->noContent();
    }

    public function price(Request $request, int $id)
    {
        $data = $request->validate(['price' => 'required|integer|min:0|max:10000000']);
        $v = $this->vehicle($id);
        $v->update($data);

        return $v->toApi();
    }

    public function sold(int $id)
    {
        $v = $this->vehicle($id);
        $v->update(['status' => 'sold', 'sold_at' => now(), 'published_at' => null]);
        Activity::log('vehicle.sold', $v);

        return $v->toApi();
    }

    public function publish(Request $request, int $id)
    {
        $published = $request->validate(['published' => 'required|boolean'])['published'];
        $v = $this->vehicle($id);
        if ($published) {
            abort_unless($v->in_showroom, 422, "Ajoutez d'abord ce véhicule au showroom.");
            if (! $v->price) {
                return response()->json(['message' => 'Indiquez un prix avant de mettre la voiture en ligne.', 'errors' => ['price' => ['Indiquez le prix.']]], 422);
            }
            $v->update(['status' => 'online', 'published_at' => $v->published_at ?? now(), 'sold_at' => null]);
        } else {
            $v->update(['published_at' => null, 'status' => $v->status === 'online' ? 'ready' : $v->status]);
            if ($v->status === 'ready') {
                $v->refreshStatus();
            }
        }

        return $v->fresh()->toApi(true);
    }

    public function history(Request $request, int $id)
    {
        $data = $request->validate(['url' => 'required|url|max:500']);
        $v = $this->vehicle($id);
        $v->update(['history_url' => $data['url']]);

        return $v->toApi();
    }

    public function description(int $id, DescriptionWriter $writer)
    {
        return ['description' => $writer->write($this->vehicle($id))];
    }

    public function export(int $id)
    {
        $v = $this->vehicle($id);
        $v->load(['photos', 'renders']);
        $latest = $v->shownRendersByPhoto();
        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $i = 1;
        foreach ($v->photos as $photo) {
            $r = $latest[$photo->id] ?? null;
            $path = match (true) {
                $photo->kind !== 'exterior', ! $r => $photo->path,
                $r->status === 'kept_original' => $photo->published_path ?? $photo->path,
                $r->status === 'approved' => $r->output_path,
                default => null,
            };
            if ($path) {
                $bytes = Media::get($path);
                // Photo principale : bandeau des vignettes choisies par le garage.
                if ($i === 1 && $v->badges) {
                    $bytes = Imaging::jpeg(Imaging::badgeBanner(Imaging::load($bytes), Badges::labels($v)), 90);
                }
                $zip->addFromString(sprintf('%02d.jpg', $i++), $bytes);
            }
        }
        $zip->addFromString('annonce.txt', trim($v->label().' '.$v->version)."\n".($v->price ? number_format($v->price, 0, ',', ' ').' €' : '')."\n\n".$v->description);
        $zip->close();

        return response()->download($tmp, ($v->plate ?: $v->vin ?: 'vehicule-'.$v->id).'.zip')->deleteFileAfterSend();
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'plate' => ($creating ? 'nullable|required_without:vin' : 'sometimes|nullable').'|string|max:20',
            'vin' => 'nullable|string|max:32',
            'type' => ['sometimes', Rule::in(Vehicle::TYPES)],
            'in_showroom' => 'sometimes|boolean',
            'make' => 'nullable|string|max:80',
            'model' => 'nullable|string|max:80',
            'version' => 'nullable|string|max:120',
            'first_registration' => 'nullable|date',
            'fuel' => ['nullable', Rule::in(Vehicle::FUELS)],
            'gearbox' => ['nullable', Rule::in(Vehicle::GEARBOXES)],
            'power_hp' => 'nullable|integer|min:0|max:2000',
            'fiscal_hp' => 'nullable|integer|min:0|max:200',
            'color' => 'nullable|string|max:60',
            'doors' => 'nullable|integer|min:1|max:9',
            'seats' => 'nullable|integer|min:1|max:9',
            'mileage' => 'nullable|integer|min:0|max:2000000',
            'price' => 'nullable|integer|min:0|max:10000000',
            'description' => 'nullable|string|max:10000',
            'equipment' => 'nullable|array',
            'equipment.*.group' => 'required_with:equipment|string|max:60',
            'equipment.*.items' => 'array',
            'equipment.*.items.*' => 'string|max:120',
            'history_url' => 'nullable|url|max:500',
            'file_number' => 'nullable|string|max:30',
            'body_type' => 'nullable|string|max:10',
            'co2' => 'nullable|integer|min:0|max:999',
            'euro_norm' => 'nullable|string|max:40',
            'critair' => ['nullable', Rule::in(array_keys(Emissions::CRITAIR_LABELS))],
            'empty_weight' => 'nullable|integer|min:0|max:9999',
            'origin' => ['nullable', Rule::in(Vehicle::ORIGINS)],
            'warranty' => 'nullable|string|max:60',
            'first_hand' => 'nullable|boolean',
            'badges' => 'nullable|array|max:8',
            'badges.*' => 'string|max:40',
            // Un employé du garage, ou un compte Mending qui fait les photos lui-même.
            'photographer_id' => ['nullable', Rule::exists('users', 'id')->where(fn ($q) => $q->where('garage_id', $this->garage()->id)->orWhere('role', 'super_admin'))],
        ]);
    }
}
