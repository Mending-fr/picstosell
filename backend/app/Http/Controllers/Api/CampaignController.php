<?php

namespace App\Http\Controllers\Api;

use App\Models\Garage;
use App\Models\InventoryAnomaly;
use App\Models\InventoryCampaign;
use App\Models\InventoryImport;
use App\Models\InventoryLocation;
use App\Models\InventoryRead;
use App\Models\InventoryReferenceList;
use App\Models\InventoryTeam;
use App\Models\InventoryZone;
use App\Models\User;
use App\Models\VehicleRemark;
use App\Models\Vehicle;
use App\Services\Access\Permissions;
use App\Services\Access\Settings;
use App\Services\Inventory\CampaignService;
use App\Services\Inventory\StockFileReader;
use App\Services\Vehicle\PlateReader;
use App\Services\Vehicle\Vin;
use App\Support\Activity;
use App\Support\Media;
use App\Support\Xlsx;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Inventaire complet : préparation (garages, import du stock, équipes et zones), comptage, clôture,
 * validation (anomalies signalées par un responsable), PV et export.
 */
class CampaignController extends Controller
{
    public function __construct(private CampaignService $service) {}

    public function index()
    {
        $g = $this->garage();

        return ['data' => InventoryCampaign::whereHas('garages', fn ($q) => $q->whereKey($g->id))
            ->with('garages', 'creator', 'validator', 'closer')->latest('id')->limit(100)->get()->map->summary()->values()];
    }

    /** Inventaires où la personne compte, avec ses zones (appli mobile). */
    public function mine(Request $request)
    {
        $g = $this->garage();
        $user = $request->user();
        $manage = Permissions::has($user, $g, 'inventory.full.manage');
        $campaigns = InventoryCampaign::whereHas('garages', fn ($q) => $q->whereKey($g->id))->where('status', 'counting')
            ->when(! $manage, fn ($q) => $q->whereHas('teams.members', fn ($m) => $m->whereKey($user->id)))
            ->with('garages')->latest('id')->get();

        return ['data' => $campaigns->map(fn ($c) => $this->field($c, $user, $g))->values()];
    }

    public function fieldView(Request $request, int $id)
    {
        $c = $this->find($id);

        return $this->field($c, $request->user(), $this->garage());
    }

    public function store(Request $request)
    {
        $g = $this->garage();
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'scheduled_on' => 'nullable|date',
            'garage_ids' => 'sometimes|array|min:1|max:30',
            'garage_ids.*' => 'integer',
        ]);
        $ids = $this->checkGarages($request->user(), $g, $data['garage_ids'] ?? [$g->id]);
        $c = InventoryCampaign::create([
            'name' => $data['name'], 'scheduled_on' => $data['scheduled_on'] ?? null, 'status' => 'draft',
            'garage_id' => $g->id, 'group_id' => $g->group_id, 'created_by' => $request->user()->id,
        ]);
        $c->garages()->sync($ids);
        Activity::log('campaign.created', $c, ['name' => $c->name, 'garage_ids' => $ids]);

        return response()->json($this->detail($c), 201);
    }

    public function show(int $id)
    {
        return $this->detail($this->find($id));
    }

    public function update(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé : il ne peut plus être modifié.');
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'scheduled_on' => 'sometimes|nullable|date',
            'garage_ids' => 'sometimes|array|min:1|max:30',
            'garage_ids.*' => 'integer',
        ]);
        $before = ['name' => $c->name, 'scheduled_on' => $c->scheduled_on?->toDateString(), 'garage_ids' => $c->garageIds()];
        if (isset($data['garage_ids'])) {
            abort_if($c->status !== 'draft', 422, 'Les garages ne se changent plus une fois le comptage ouvert.');
            abort_unless(in_array($this->garage()->id, $data['garage_ids'], true), 422, 'Le garage courant doit faire partie de l\'inventaire.');
            $c->garages()->sync($this->checkGarages(request()->user(), $this->garage(), $data['garage_ids']));
        }
        $c->update(collect($data)->only(['name', 'scheduled_on'])->all());
        Activity::log('campaign.updated', $c, Activity::diff($before, ['name' => $c->name, 'scheduled_on' => $c->scheduled_on?->toDateString(), 'garage_ids' => $c->garageIds()]));

        return $this->detail($c->fresh());
    }

    public function destroy(int $id)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'draft', 422, 'Seul un inventaire en préparation peut être supprimé.');
        Activity::log('campaign.deleted', $c, ['name' => $c->name]);
        $c->delete();

        return response()->noContent();
    }

    // ----- Import du stock (DMS) -----

    public function import(Request $request, int $id, StockFileReader $reader)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        abort_if($c->status !== 'draft', 422, 'Le stock attendu s\'importe avant d\'ouvrir le comptage.');
        $data = $request->validate([
            'file' => 'required|file|max:10240',
            'type' => ['nullable', Rule::in(Settings::TYPES)],
        ]);
        $read = $reader->read($request->file('file')->get(), $data['type'] ?? null);
        abort_if(! $read['rows'] && $read['errors'], 422, $read['errors'][0]['message'] ?? 'Fichier illisible.');
        $imp = InventoryImport::create([
            'campaign_id' => $c->id, 'user_id' => $request->user()->id, 'filename' => mb_substr($request->file('file')->getClientOriginalName(), 0, 190),
            'type' => $read['type'], 'stock_date' => $read['stock_date'], 'status' => 'preview', 'rows' => $read['rows'],
            'report' => ['errors' => $read['errors'], 'ignored_columns' => $read['ignored_columns'], 'columns' => $read['columns']],
        ]);
        Activity::log('campaign.import_previewed', $c, ['import_id' => $imp->id, 'filename' => $imp->filename, 'rows' => count($read['rows']), 'errors' => count($read['errors'])]);

        return response()->json($this->service->preview($c, $imp), 201);
    }

    public function showImport(int $id, int $importId)
    {
        $c = $this->find($id);

        return $this->service->preview($c, $c->imports()->findOrFail($importId));
    }

    public function applyImport(Request $request, int $id, int $importId)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'draft', 422, 'Le stock attendu s\'importe avant d\'ouvrir le comptage.');
        $imp = $c->imports()->findOrFail($importId);
        abort_if($imp->status !== 'preview', 422, 'Ce fichier a déjà été traité.');
        $data = $request->validate([
            'mappings' => 'sometimes|array|max:200',
            'mappings.*.label' => 'required|string|max:120',
            'mappings.*.garage_id' => 'required|integer',
            'mappings.*.location_id' => 'nullable|integer',
            'default_garage_id' => 'nullable|integer',
        ]);
        $garageIds = $c->garageIds();
        abort_if(isset($data['default_garage_id']) && ! in_array((int) $data['default_garage_id'], $garageIds, true), 422, 'Garage inconnu pour cet inventaire.');
        foreach ($data['mappings'] ?? [] as $m) {
            if (! empty($m['location_id'])) {
                $garage = Garage::find($m['garage_id']);
                abort_if(! $garage || ! InventoryLocation::visibleFrom($garage)->whereKey($m['location_id'])->exists(), 422, "Lieu inconnu pour « {$m['label']} ».");
            }
        }
        $types = Garage::whereIn('id', $garageIds)->get()->mapWithKeys(fn ($g) => [$g->id => $g->vehicleTypes()])->all();
        $stats = $this->service->apply($c, $imp, $data['mappings'] ?? [], $data['default_garage_id'] ?? null, $types);

        return ['stats' => $stats, 'campaign' => $this->detail($c->fresh())];
    }

    public function cancelImport(int $id, int $importId)
    {
        $c = $this->find($id);
        $imp = $c->imports()->findOrFail($importId);
        abort_if($imp->status !== 'preview', 422, 'Un fichier déjà importé ne s\'annule pas : importez un fichier corrigé.');
        $imp->update(['status' => 'cancelled', 'rows' => []]);

        return response()->noContent();
    }

    /** Stock attendu, avec la dernière lecture de chaque véhicule. */
    public function expected(Request $request, int $id)
    {
        $c = $this->find($id);
        $filters = $request->validate([
            'garage_id' => 'nullable|integer',
            'type' => ['nullable', Rule::in(Settings::TYPES)],
            'seen' => ['nullable', Rule::in(['yes', 'no'])],
            'q' => 'nullable|string|max:40',
        ]);
        $last = $this->service->lastReads($c);
        $rows = $c->expected()->with('vehicle', 'garage', 'location')
            ->when($filters['garage_id'] ?? null, fn ($q, $v) => $q->where('garage_id', $v))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->get()
            ->map(function ($e) use ($last) {
                $r = $last->get($e->vehicle_id);
                $v = $e->vehicle;

                return [
                    'vehicle_id' => $e->vehicle_id, 'type' => $e->type, 'garage_id' => $e->garage_id, 'garage' => $e->garage?->name,
                    'plate' => $v?->plate, 'vin' => $v?->vin, 'label' => $v?->label(), 'color' => $v?->color,
                    'dms_dossier' => $e->dms_dossier, 'dms_location' => $e->dms_location, 'location' => $e->location?->name,
                    'last_read' => $r ? ['at' => $r->read_at?->toIso8601String(), 'user' => $r->user?->name, 'garage_id' => $r->garage_id, 'garage' => $r->garage?->name, 'location' => $r->location?->name, 'zone' => $r->zone?->name] : null,
                ];
            });
        if ($s = $filters['seen'] ?? null) {
            $rows = $rows->filter(fn ($r) => $s === 'yes' ? $r['last_read'] : ! $r['last_read']);
        }
        if ($q = $filters['q'] ?? null) {
            $q = mb_strtoupper(preg_replace('/[\s-]/', '', $q));
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtoupper(str_replace('-', '', (string) $r['plate'])), $q) || str_contains((string) $r['vin'], $q) || str_contains(mb_strtoupper((string) $r['dms_dossier']), $q) || str_contains(mb_strtoupper((string) $r['label']), $q));
        }

        return ['data' => $rows->values()];
    }

    // ----- Équipes -----

    /** De quoi composer les équipes : personnes qui peuvent compter dans un garage de l'inventaire, lieux et zones de chaque garage. */
    public function setup(int $id)
    {
        $c = $this->find($id);
        $garages = $c->garages;
        $ids = $garages->pluck('id');
        $groupIds = $garages->pluck('group_id')->filter()->unique();
        $candidates = User::where(fn ($q) => $q->whereIn('garage_id', $ids)
            ->orWhereHas('extraGarages', fn ($e) => $e->whereIn('garages.id', $ids))
            ->orWhere(fn ($g) => $g->where('role', 'group_admin')->whereIn('group_id', $groupIds)))
            ->orderBy('name')->get();
        // Comptes créés pendant une préparation et pas encore activés.
        $pending = \App\Models\Invitation::pending()->whereIn('user_id', $candidates->pluck('id'))->pluck('user_id');
        $people = $candidates->map(fn (User $u) => $this->personRow($u, $garages, $pending->contains($u->id)))
            ->filter(fn ($p) => $p['garage_ids']->isNotEmpty())->values();

        return [
            'people' => $people,
            // Peut ouvrir à quelqu'un un autre garage du groupe (droit paramètres du groupe).
            'can_grant_access' => $garages->contains(fn ($g) => $this->canGrantAccess($g)),
            'locations' => $garages->mapWithKeys(fn ($g) => [$g->id => InventoryLocation::visibleFrom($g)->with('zones')->orderBy('position')->get()->map->toApi()->values()]),
            'garages' => $garages->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values(),
        ];
    }

    /**
     * Une personne proposée pour les équipes : garages où elle peut compter, et garages du groupe
     * où elle le pourrait si on lui en ouvrait l'accès.
     */
    private function personRow(User $u, $garages, bool $pending): array
    {
        $canCount = $garages->filter(fn ($g) => Permissions::has($u, $g, 'inventory.full.count'));
        $homeGroup = $u->group_id ?? $u->garage?->group_id;

        return [
            'id' => $u->id, 'name' => $u->name, 'role_label' => User::ROLE_LABELS[$u->role] ?? $u->role,
            'garage_ids' => $canCount->filter(fn ($g) => $u->canAccessGarage($g))->pluck('id')->values(),
            'grantable_ids' => $canCount->filter(fn ($g) => ! $u->canAccessGarage($g) && $g->group_id && $g->group_id === $homeGroup)->pluck('id')->values(),
            'pending' => $pending,
        ];
    }

    private function canGrantAccess(Garage $g): bool
    {
        $me = request()->user();

        return $g->group_id && $me->canAccessGarage($g) && Permissions::has($me, $g, 'settings.group') && ($me->isSuperAdmin() || $me->group_id === $g->group_id);
    }

    /** Ouvre à une personne du groupe l'accès à un garage de l'inventaire, pour qu'elle puisse y compter. */
    public function grantAccess(Request $request, int $id, int $userId)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $data = $request->validate(['garage_id' => ['required', 'integer', Rule::in($c->garageIds())]]);
        $g = Garage::findOrFail($data['garage_id']);
        abort_unless($this->canGrantAccess($g), 403, "Seul l'administrateur du groupe peut ouvrir l'accès à un garage.");
        $u = User::findOrFail($userId);
        abort_unless(($u->group_id ?? $u->garage?->group_id) === $g->group_id, 422, "{$u->name} ne fait pas partie du groupe de {$g->name}.");
        if (! $u->canAccessGarage($g)) {
            $before = $u->extraGarages()->pluck('garages.id')->all();
            $u->extraGarages()->syncWithoutDetaching([$g->id]);
            Activity::log('user.access_updated', $u, ['from' => $before, 'to' => $u->extraGarages()->pluck('garages.id')->all(), 'campaign' => $c->name]);
        }
        $pending = \App\Models\Invitation::pending()->where('user_id', $u->id)->exists();

        return $this->personRow($u->fresh(), $c->garages, $pending);
    }

    /**
     * Crée une personne pendant la préparation : le compte existe tout de suite (on peut le mettre dans une équipe)
     * et un lien d'activation lui permet de choisir son mot de passe. Rôles limités au comptage et à la validation.
     */
    public function storePerson(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'nullable|email|max:160',
            'role' => ['required', Rule::in(['counter', 'declarant'])],
            'garage_id' => ['required', 'integer', Rule::in($c->garageIds())],
        ], ['name.required' => 'Indiquez le prénom et le nom.', 'garage_id.in' => "Choisissez un garage de l'inventaire."]);
        $garage = Garage::findOrFail($data['garage_id']);
        abort_unless($request->user()->canAccessGarage($garage), 403, "Vous n'avez pas accès à ce garage.");

        [$user, $inv] = app(\App\Services\Team\InvitationService::class)->createAccount($data, $request->user());
        Activity::log('user.created', $user, ['name' => $user->name, 'role' => $user->role, 'garage' => $garage->name, 'campaign' => $c->name]);

        return response()->json([
            'person' => $this->personRow($user, $c->garages, true),
            'invitation' => $inv->toApi(),
        ], 201);
    }

    /** Crée un lieu (et ses zones) d'un garage de l'inventaire, sans passer par les réglages. */
    public function storeLocation(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'garage_id' => ['required', 'integer', Rule::in($c->garageIds())],
            'name' => ['required', 'string', 'max:60', Rule::unique('inventory_locations', 'name')->where('garage_id', $request->input('garage_id'))],
            'vehicle_types' => 'sometimes|nullable|array',
            'vehicle_types.*' => [Rule::in(Settings::TYPES)],
            'zones' => 'sometimes|array|max:30',
            'zones.*.name' => 'required|string|max:60|distinct',
            'zones.*.vehicle_types' => 'sometimes|nullable|array',
            'zones.*.vehicle_types.*' => [Rule::in(Settings::TYPES)],
        ], ['name.required' => 'Donnez un nom au lieu.', 'name.unique' => 'Ce garage a déjà un lieu de ce nom.', 'zones.*.name.distinct' => 'Deux zones portent le même nom.']);
        $garage = Garage::findOrFail($data['garage_id']);
        abort_unless($request->user()->canAccessGarage($garage), 403, "Vous n'avez pas accès à ce garage.");

        $locTypes = Settings::orderTypes($data['vehicle_types'] ?? null);
        foreach ($data['zones'] ?? [] as $z) {
            InventoryLocationController::checkWithin(Settings::orderTypes($z['vehicle_types'] ?? null), $locTypes);
        }
        $loc = DB::transaction(function () use ($data, $garage, $locTypes) {
            $loc = InventoryLocation::create(['garage_id' => $garage->id, 'name' => $data['name'], 'vehicle_types' => $locTypes, 'position' => (int) InventoryLocation::where('garage_id', $garage->id)->max('position') + 1]);
            foreach (array_values($data['zones'] ?? []) as $i => $z) {
                $loc->zones()->create(['name' => trim($z['name']), 'vehicle_types' => Settings::orderTypes($z['vehicle_types'] ?? null), 'position' => $i + 1]);
            }

            return $loc;
        });
        Activity::log('location.created', $loc, ['name' => $loc->name, 'scope' => 'garage', 'garage' => $garage->name, 'campaign' => $c->name]);

        return response()->json($loc->load('zones')->toApi() + ['garage_id' => $garage->id], 201);
    }

    public function storeTeam(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $team = DB::transaction(function () use ($request, $c) {
            $team = $c->teams()->create(['name' => 'Équipe']);
            $this->saveTeam($request, $c, $team);

            return $team;
        });

        return response()->json($team->fresh()->toApi(), 201);
    }

    public function updateTeam(Request $request, int $id, int $teamId)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $team = $c->teams()->findOrFail($teamId);
        DB::transaction(fn () => $this->saveTeam($request, $c, $team));

        return $team->fresh()->toApi();
    }

    public function destroyTeam(int $id, int $teamId)
    {
        $c = $this->find($id);
        abort_if($c->isLocked(), 422, 'Cet inventaire est validé.');
        $team = $c->teams()->findOrFail($teamId);
        Activity::log('campaign.team_deleted', $c, ['team' => $team->name]);
        $team->delete();

        return response()->noContent();
    }

    // ----- Comptage -----

    public function start(int $id)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'draft', 422, 'Le comptage a déjà été ouvert.');
        abort_if(! $c->teams()->exists(), 422, 'Créez au moins une équipe avant d\'ouvrir le comptage.');
        if (! $c->expected()->exists()) {
            // Sans import, le stock attendu est celui des véhicules connus des garages (types activés).
            foreach ($c->garages as $g) {
                $types = $g->vehicleTypes();
                foreach ($g->vehicles()->whereNotIn('status', ['sold', 'archived'])->whereIn('type', $types)->get() as $v) {
                    $c->expected()->firstOrCreate(['vehicle_id' => $v->id], ['garage_id' => $g->id, 'type' => $v->type, 'dms_dossier' => $v->dms_dossier, 'dms_location' => $v->dms_location]);
                }
            }
        }
        $c->update(['status' => 'counting', 'counting_started_at' => now()]);
        Activity::log('campaign.counting_started', $c, ['expected' => $c->expected()->count()]);

        return $this->detail($c);
    }

    public function close(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'counting', 422, 'Le comptage n\'est pas ouvert.');
        $c->update(['status' => 'validating', 'counting_closed_at' => now(), 'counting_closed_by' => $request->user()->id]);
        // Les tournées encore ouvertes le restent : une lecture envoyée plus tard (téléphone hors réseau) est acceptée et marquée en retard.
        $running = $c->tours()->where('status', 'running')->count();
        $this->service->reconcile($c);
        Activity::log('campaign.counting_closed', $c, ['running_tours' => $running, 'anomalies' => $c->anomalies()->count()]);

        return $this->detail($c->fresh());
    }

    public function reopen(int $id)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'validating', 422, 'Le comptage ne peut être rouvert que pendant la validation.');
        $c->update(['status' => 'counting', 'counting_closed_at' => null, 'counting_closed_by' => null]);
        Activity::log('campaign.reopened', $c);

        return $this->detail($c);
    }

    public function progress(int $id)
    {
        $c = $this->find($id);
        $last = $this->service->lastReads($c);
        $expected = $c->expected()->get();
        $garages = $c->garages->map(function ($g) use ($expected, $last) {
            $mine = $expected->where('garage_id', $g->id);
            $seenHere = $mine->filter(fn ($e) => ($r = $last->get($e->vehicle_id)) && $r->garage_id === $g->id)->count();
            $seenElsewhere = $mine->filter(fn ($e) => ($r = $last->get($e->vehicle_id)) && $r->garage_id !== $g->id)->count();

            return [
                'id' => $g->id, 'name' => $g->name, 'expected' => $mine->count(), 'seen' => $seenHere, 'seen_elsewhere' => $seenElsewhere,
                'by_type' => $mine->groupBy('type')->map(fn ($items) => ['expected' => $items->count(), 'seen' => $items->filter(fn ($e) => $last->has($e->vehicle_id))->count()]),
            ];
        })->values();
        $teams = $c->teams()->with('members')->get()->map(function ($t) use ($c) {
            $reads = InventoryRead::where('campaign_id', $c->id)->whereIn('inventory_id', $c->tours()->where('team_id', $t->id)->pluck('id'));

            return [
                'id' => $t->id, 'name' => $t->name, 'members' => $t->members->pluck('name'),
                'reads' => (clone $reads)->count(), 'last_read_at' => (clone $reads)->max('read_at'),
                'running' => $c->tours()->where('team_id', $t->id)->where('status', 'running')->exists(),
            ];
        })->values();
        $recent = InventoryRead::where('campaign_id', $c->id)->with('user', 'garage', 'zone', 'location', 'vehicle')->latest('read_at')->limit(30)->get()->map->toApi();

        // Avancement zone par zone : chaque zone assignée à une équipe, plus les comptages faits hors des zones assignées.
        $tours = $c->tours()->with('zone.location', 'location', 'garage', 'user', 'team')->withCount('reads')->withMax('reads', 'read_at')->get();
        $used = [];
        $zoneRow = function (string $label, ?string $garage, ?string $team, $matching) use (&$used) {
            foreach ($matching as $t) {
                $used[$t->id] = true;
            }

            return [
                'label' => $label, 'garage' => $garage, 'team' => $team,
                'state' => $matching->contains('status', 'running') ? 'running' : ($matching->isNotEmpty() ? 'done' : 'todo'),
                'reads' => (int) $matching->sum('reads_count'), 'last_read_at' => $matching->max('reads_max_read_at'),
            ];
        };
        $tourLabel = fn ($t) => $t->zone ? trim(($t->zone->location?->name ? $t->zone->location->name.' · ' : '').$t->zone->name) : ($t->location?->name ?? 'Tout le garage');
        $zones = collect();
        foreach ($c->teams()->with('assignments.zone.location', 'assignments.location', 'assignments.garage')->get() as $team) {
            $mine = $tours->where('team_id', $team->id);
            foreach ($team->assignments as $a) {
                $api = $a->toApi();
                $label = $api['zone'] ? trim(($api['location'] ? $api['location'].' · ' : '').$api['zone']) : ($api['location'] ?? 'Tout le garage');
                $zones->push($zoneRow($label, $api['garage'], $team->name, $mine->filter(fn ($t) => $a->zone_id
                    ? $t->zone_id === $a->zone_id
                    : ($a->location_id ? ! $t->zone_id && $t->location_id === $a->location_id : ! $t->zone_id && ! $t->location_id && $t->garage_id === $a->garage_id))));
            }
            if ($team->assignments->isEmpty() && $mine->isEmpty()) {
                $zones->push($zoneRow('Tout le garage', null, $team->name, collect()));
            }
        }
        foreach ($tours->reject(fn ($t) => isset($used[$t->id]))->groupBy(fn ($t) => $t->garage_id.'|'.$tourLabel($t).'|'.($t->team_id ?? 'u'.$t->user_id)) as $group) {
            $t = $group->first();
            $zones->push($zoneRow($tourLabel($t), $t->garage?->name, $t->team?->name ?? $t->user?->name, $group));
        }

        return [
            'campaign' => $c->summary(),
            'expected' => $expected->count(),
            'seen' => $last->filter(fn ($r, $vid) => $expected->contains('vehicle_id', $vid))->count(),
            // Véhicules connus mais non attendus, plus identifiants lus qui ne correspondent à aucun véhicule.
            'unknown_reads' => $last->filter(fn ($r, $vid) => ! $expected->contains('vehicle_id', $vid))->count()
                + InventoryRead::where('campaign_id', $c->id)->whereNull('vehicle_id')->distinct()->count('identifier'),
            'garages' => $garages,
            'teams' => $teams,
            'zones' => $zones->values(),
            'recent' => $recent,
        ];
    }

    // ----- Validation -----

    public function anomalies(Request $request, int $id)
    {
        $c = $this->find($id);
        $f = $request->validate([
            'kind' => ['nullable', Rule::in(InventoryAnomaly::KINDS)],
            'state' => ['nullable', Rule::in(['open', 'resolved'])],
            'garage_id' => 'nullable|integer',
            'refresh' => 'nullable|boolean',
        ]);
        if (($f['refresh'] ?? false) && $c->status === 'validating') {
            $this->service->reconcile($c);
        }
        $list = $c->anomalies()->with('resolution.user', 'resolution.attachments', 'vehicle', 'garage')
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['garage_id'] ?? null, fn ($q, $v) => $q->where('garage_id', $v))
            ->when(($f['state'] ?? null) === 'open', fn ($q) => $q->whereDoesntHave('resolution'))
            ->when(($f['state'] ?? null) === 'resolved', fn ($q) => $q->whereHas('resolution'))
            ->orderByRaw("case kind when 'missing' then 0 when 'other_site' then 1 when 'not_in_stock' then 2 when 'id_mismatch' then 3 when 'wrong_zone' then 4 else 5 end")->orderBy('id')
            ->get();

        return [
            'data' => $list->map->toApi()->values(),
            'totals' => $this->service->totals($c),
            'kinds' => collect(InventoryAnomaly::KIND_LABELS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
        ];
    }

    /** Remarques sur l'état des véhicules notées pendant le comptage (pare-brise cassé, pneu crevé…). */
    public function remarks(Request $request, int $id)
    {
        $c = $this->find($id);
        $f = $request->validate(['tag' => ['nullable', Rule::in(array_keys(VehicleRemark::TAGS))], 'garage_id' => 'nullable|integer']);
        $list = VehicleRemark::where('campaign_id', $c->id)->with('vehicle', 'user', 'garage', 'location', 'zone')
            ->when($f['tag'] ?? null, fn ($q, $t) => $q->whereJsonContains('tags', $t))
            ->when($f['garage_id'] ?? null, fn ($q, $g) => $q->where('garage_id', $g))
            ->orderByDesc('noted_at')->orderByDesc('id')->get();

        return [
            'data' => $list->map->toApi()->values(),
            'tags' => collect(VehicleRemark::TAGS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
        ];
    }

    public function resolve(Request $request, int $id, int $anomalyId)
    {
        $c = $this->find($id);
        $this->checkResolvable($c);
        $a = $c->anomalies()->findOrFail($anomalyId);
        $data = $this->resolutionData($request, [$a->kind]);
        $this->saveResolution($a, $data, $request->user()->id);

        return $a->fresh()->toApi();
    }

    public function unresolve(int $id, int $anomalyId)
    {
        $c = $this->find($id);
        $this->checkResolvable($c);
        $a = $c->anomalies()->findOrFail($anomalyId);
        if ($a->resolution) {
            Activity::log('campaign.resolution_deleted', $c, ['anomaly_id' => $a->id, 'outcome' => $a->resolution->outcome, 'identifier' => $a->identifier ?? $a->vehicle_id]);
            $a->resolution->delete();
        }

        return $a->fresh()->toApi();
    }

    /** Même signalement pour plusieurs anomalies (ex. : 12 véhicules à l'atelier). */
    public function bulk(Request $request, int $id)
    {
        $c = $this->find($id);
        $this->checkResolvable($c);
        $ids = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer'])['ids'];
        $list = $c->anomalies()->whereIn('id', $ids)->get();
        abort_if($list->count() !== count(array_unique($ids)), 422, 'Anomalie inconnue.');
        $data = $this->resolutionData($request, $list->pluck('kind')->unique()->all());
        DB::transaction(fn () => $list->each(fn ($a) => $this->saveResolution($a, $data, $request->user()->id)));

        return ['updated' => $list->count()];
    }

    public function attach(Request $request, int $id, int $anomalyId)
    {
        $c = $this->find($id);
        $this->checkResolvable($c);
        $a = $c->anomalies()->with('resolution')->findOrFail($anomalyId);
        abort_if(! $a->resolution, 422, 'Signalez d\'abord l\'anomalie, puis joignez le document.');
        abort_if($a->resolution->attachments()->count() >= 10, 422, 'Dix documents au plus par anomalie.');
        $data = $request->validate([
            'file' => 'required|file|max:15360|mimes:jpg,jpeg,png,webp,heic,pdf',
            'kind' => ['nullable', Rule::in(['repair_order', 'rental_contract', 'photo', 'other'])],
        ]);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $path = Media::put("campaigns/{$c->id}/attachments/".Str::uuid().".{$ext}", $file->get(), $file->getMimeType() ?: 'application/octet-stream');
        $a->resolution->attachments()->create(['kind' => $data['kind'] ?? 'other', 'path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 190), 'user_id' => $request->user()->id]);
        Activity::log('campaign.attachment_added', $c, ['anomaly_id' => $a->id, 'name' => $file->getClientOriginalName()]);

        return $a->fresh()->toApi();
    }

    /**
     * Liste d'OR en cours ou de VR chez les clients (CSV) : chaque ligne qui désigne un véhicule manquant devient une proposition de signalement.
     */
    public function reference(Request $request, int $id)
    {
        $c = $this->find($id);
        $this->checkResolvable($c);
        $data = $request->validate([
            'file' => 'required|file|max:5120',
            'kind' => ['required', Rule::in(['repair_orders', 'rentals'])],
        ]);
        $rows = $this->readReferenceCsv($request->file('file')->get());
        abort_if(! $rows, 422, 'Aucune ligne avec un VIN ou une plaque dans ce fichier.');
        InventoryReferenceList::create(['campaign_id' => $c->id, 'kind' => $data['kind'], 'filename' => mb_substr($request->file('file')->getClientOriginalName(), 0, 190), 'rows' => $rows, 'user_id' => $request->user()->id]);
        $outcome = $data['kind'] === 'repair_orders' ? 'repair_order' : 'customer_rental';
        $missing = $c->anomalies()->where('kind', 'missing')->whereDoesntHave('resolution')->with('vehicle')->get();
        $suggestions = [];
        foreach ($missing as $a) {
            $v = $a->vehicle;
            if (! $v) {
                continue;
            }
            foreach ($rows as $r) {
                if (($r['vin'] && $v->vin && strtoupper($v->vin) === $r['vin']) || ($r['plate'] && $v->plate && $v->plate === $r['plate'])) {
                    $suggestions[] = ['anomaly_id' => $a->id, 'vehicle' => $v->label(), 'plate' => $v->plate, 'vin' => $v->vin, 'outcome' => $outcome, 'outcome_label' => InventoryAnomaly::OUTCOME_LABELS[$outcome], 'reference' => $r['reference']];
                    break;
                }
            }
        }
        Activity::log('campaign.reference_imported', $c, ['kind' => $data['kind'], 'rows' => count($rows), 'suggestions' => count($suggestions)]);

        return ['rows' => count($rows), 'suggestions' => $suggestions];
    }

    public function validateCampaign(Request $request, int $id)
    {
        $c = $this->find($id);
        abort_if($c->status !== 'validating', 422, 'Clôturez le comptage avant de valider.');
        $data = $request->validate([
            'with_reserves' => 'sometimes|boolean',
            'reserves' => 'nullable|string|max:5000',
        ]);
        $this->service->reconcile($c);
        $open = $c->anomalies()->whereDoesntHave('resolution')->count();
        $withReserves = (bool) ($data['with_reserves'] ?? false);
        abort_if($open && ! $withReserves, 422, "Il reste {$open} anomalie(s) à signaler. Signalez-les ou validez avec réserves.");
        abort_if($withReserves && trim((string) ($data['reserves'] ?? '')) === '', 422, 'Décrivez les réserves.');
        $this->service->validate($c, $request->user()->id, $withReserves, $data['reserves'] ?? null);

        return $this->detail($c->fresh());
    }

    // ----- Exports -----

    public function export(int $id)
    {
        $c = $this->find($id);
        $last = $this->service->lastReads($c);
        $expected = $c->expected()->with('vehicle', 'garage')->get();
        $anomalies = $c->anomalies()->with('resolution.user', 'vehicle', 'garage')->get()->keyBy('vehicle_id');
        $xlsx = new Xlsx;
        $xlsx->sheet('Stock attendu', ['Garage', 'Type', 'Dossier', 'Plaque', 'VIN', 'Véhicule', 'Lieu DMS', 'Compté', 'Dernière lecture', 'Par', 'Garage lu', 'Lieu lu', 'Zone lue', 'Anomalie', 'Signalement', 'Référence'],
            $expected->map(function ($e) use ($last, $anomalies) {
                $r = $last->get($e->vehicle_id);
                $a = $anomalies->get($e->vehicle_id);

                return [$e->garage?->name, $e->type, $e->dms_dossier, $e->vehicle?->plate, $e->vehicle?->vin, $e->vehicle?->label(), $e->dms_location,
                    $r ? 'oui' : 'non', $r?->read_at?->format('d/m/Y H:i:s'), $r?->user?->name, $r?->garage?->name, $r?->location?->name, $r?->zone?->name,
                    $a ? InventoryAnomaly::KIND_LABELS[$a->kind] : null, $a?->resolution ? InventoryAnomaly::OUTCOME_LABELS[$a->resolution->outcome] ?? $a->resolution->outcome : null, $a?->resolution?->reference];
            }));
        $xlsx->sheet('Anomalies', ['Type d\'anomalie', 'Garage', 'Véhicule', 'Plaque', 'VIN', 'Plaque ou VIN lu', 'Signalement', 'Référence', 'Commentaire', 'Signalé par', 'Le'],
            $c->anomalies()->with('resolution.user', 'vehicle', 'garage')->get()->map(fn ($a) => [
                InventoryAnomaly::KIND_LABELS[$a->kind], $a->garage?->name, $a->vehicle?->label(), $a->vehicle?->plate, $a->vehicle?->vin, $a->identifier,
                $a->resolution ? InventoryAnomaly::OUTCOME_LABELS[$a->resolution->outcome] ?? $a->resolution->outcome : 'À signaler',
                $a->resolution?->reference, $a->resolution?->comment, $a->resolution?->user?->name, $a->resolution?->updated_at?->format('d/m/Y H:i'),
            ]));
        $xlsx->sheet('Remarques', ['Date', 'Garage', 'Véhicule', 'Plaque', 'VIN', 'Plaque ou VIN lu', 'Défauts', 'Commentaire', 'Lieu', 'Zone', 'Par', 'Photo'],
            VehicleRemark::where('campaign_id', $c->id)->with('vehicle', 'user', 'garage', 'location', 'zone')->orderBy('noted_at')->get()->map(fn ($r) => [
                $r->noted_at?->format('d/m/Y H:i'), $r->garage?->name, $r->vehicle?->label(), $r->vehicle?->plate, $r->vehicle?->vin, $r->identifier,
                collect($r->tags ?? [])->map(fn ($t) => VehicleRemark::TAGS[$t] ?? $t)->implode(', '), $r->text, $r->location?->name, $r->zone?->name, $r->user?->name, $r->photo_path ? 'oui' : 'non',
            ]));
        $xlsx->sheet('Lectures', ['Date', 'Identifiant', 'Nature', 'Plaque lue avec', 'Garage', 'Lieu', 'Zone', 'Par', 'Appareil', 'Véhicule', 'Après clôture'],
            $c->reads()->with('user', 'garage', 'location', 'zone', 'vehicle')->orderBy('read_at')->get()->map(fn ($r) => [
                $r->read_at?->format('d/m/Y H:i:s'), $r->identifier, $r->kind === 'vin' ? 'VIN' : 'Plaque', $r->paired, $r->garage?->name, $r->location?->name, $r->zone?->name,
                $r->user?->name, $r->device, $r->vehicle?->label(), $r->late ? 'oui' : 'non',
            ]));
        Activity::log('campaign.exported', $c, ['format' => 'xlsx']);
        $name = 'inventaire-'.Str::slug($c->name).'.xlsx';

        return response($xlsx->output(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }

    public function pv(int $id)
    {
        $c = $this->find($id);
        $c->load('garages', 'validator', 'closer', 'creator');
        $html = view('documents.inventory-pv', [
            'c' => $c,
            'totals' => $this->service->totals($c),
            'teams' => $c->teams()->with('members')->get(),
            'anomalies' => $c->anomalies()->with('resolution.user', 'vehicle', 'garage')->get(),
            'remarks' => VehicleRemark::where('campaign_id', $c->id)->with('vehicle', 'user', 'garage')->orderBy('noted_at')->get(),
            'kindLabels' => InventoryAnomaly::KIND_LABELS,
            'outcomeLabels' => InventoryAnomaly::OUTCOME_LABELS,
            'fonts' => resource_path('fonts'),
        ])->render();
        $cache = storage_path('fonts');
        if (! is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $opt = new Options;
        $opt->setChroot([resource_path(), $cache]);
        $opt->setFontDir($cache);
        $opt->setFontCache($cache);
        $opt->setIsRemoteEnabled(false);
        $opt->setDefaultFont('Carlito');
        $pdf = new Dompdf($opt);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        Activity::log('campaign.exported', $c, ['format' => 'pv']);
        $name = 'pv-inventaire-'.Str::slug($c->name).'.pdf';

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    // ----- Outils -----

    private function find(int $id): InventoryCampaign
    {
        $g = $this->garage();

        return InventoryCampaign::whereHas('garages', fn ($q) => $q->whereKey($g->id))->with('garages')->findOrFail($id);
    }

    private function detail(InventoryCampaign $c): array
    {
        $c->load('garages', 'creator', 'validator', 'closer');

        return $c->summary() + [
            'teams' => $c->teams()->get()->map->toApi()->values(),
            'imports' => $c->imports()->with('user')->latest('id')->get()->map(fn ($i) => [
                'id' => $i->id, 'filename' => $i->filename, 'type' => $i->type, 'status' => $i->status, 'stock_date' => $i->stock_date?->toDateString(),
                'rows_count' => count($i->rows ?? []), 'applied' => $i->report['applied'] ?? null, 'user' => $i->user?->name, 'created_at' => $i->created_at?->toIso8601String(),
            ])->values(),
            'expected_by_garage' => $c->expected()->selectRaw('garage_id, type, count(*) as n')->groupBy('garage_id', 'type')->get()
                ->map(fn ($r) => ['garage_id' => $r->garage_id, 'type' => $r->type, 'count' => (int) $r->n])->values(),
            'totals' => in_array($c->status, ['validating', 'validated'], true) ? $this->service->totals($c) : null,
        ];
    }

    /** Ce qu'une personne doit compter dans cet inventaire, pour le garage courant. */
    private function field(InventoryCampaign $c, User $user, Garage $g): array
    {
        $teams = $c->teams()->whereHas('members', fn ($q) => $q->whereKey($user->id))->with('assignments.zone.location', 'assignments.location', 'members')->get();
        $assignments = $teams->flatMap(fn ($t) => $t->assignments->where('garage_id', $g->id)->map(fn ($a) => $a->toApi() + ['team_id' => $t->id, 'team' => $t->name]))->values();
        $tours = $c->tours()->where('user_id', $user->id)->where('garage_id', $g->id)->latest('id')->get();

        return $c->summary() + [
            'teams' => $teams->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'members' => $t->members->pluck('name')])->values(),
            'assignments' => $assignments,
            'expected_here' => $c->expected()->where('garage_id', $g->id)->count(),
            'tours' => $tours->map(fn ($t) => ['id' => $t->id, 'status' => $t->status, 'zone_id' => $t->zone_id, 'location_id' => $t->location_id, 'started_at' => $t->created_at?->toIso8601String()])->values(),
        ];
    }

    /** Garages choisis : accessibles à la personne et du même groupe que le garage courant. */
    private function checkGarages(User $user, Garage $current, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $garages = Garage::whereIn('id', $ids)->get();
        abort_if($garages->count() !== count($ids), 422, 'Garage inconnu.');
        foreach ($garages as $g) {
            abort_unless($user->canAccessGarage($g), 403, "Vous n'avez pas accès au garage {$g->name}.");
            abort_if($g->id !== $current->id && (! $current->group_id || $g->group_id !== $current->group_id), 422, "Le garage {$g->name} ne fait pas partie du même groupe.");
            abort_unless(Settings::for($g)['inventory_full'], 422, "L'inventaire complet n'est pas activé pour le garage {$g->name}.");
        }

        return $ids;
    }

    private function saveTeam(Request $request, InventoryCampaign $c, InventoryTeam $team): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'member_ids' => 'required|array|min:1|max:10',
            'member_ids.*' => 'integer',
            'assignments' => 'sometimes|array|max:60',
            'assignments.*.garage_id' => 'required|integer',
            'assignments.*.location_id' => 'nullable|integer',
            'assignments.*.zone_id' => 'nullable|integer',
        ]);
        $garageIds = $c->garageIds();
        $garages = Garage::whereIn('id', $garageIds)->get()->keyBy('id');
        $assignments = [];
        foreach ($data['assignments'] ?? [] as $a) {
            $g = $garages->get((int) $a['garage_id']);
            abort_if(! $g, 422, 'Garage hors de cet inventaire.');
            $zone = ! empty($a['zone_id']) ? InventoryZone::find($a['zone_id']) : null;
            $locationId = $zone?->location_id ?? ($a['location_id'] ?? null);
            abort_if(! empty($a['zone_id']) && ! $zone, 422, 'Zone inconnue.');
            abort_if($locationId && ! InventoryLocation::visibleFrom($g)->whereKey($locationId)->exists(), 422, "Lieu inconnu pour le garage {$g->name}.");
            $assignments[] = ['garage_id' => $g->id, 'zone_id' => $zone?->id, 'location_id' => $zone ? null : $locationId];
        }
        $users = User::whereIn('id', $data['member_ids'])->get();
        abort_if($users->count() !== count(array_unique($data['member_ids'])), 422, 'Personne inconnue.');
        $neededGarages = collect($assignments)->pluck('garage_id')->unique();
        foreach ($users as $u) {
            foreach ($neededGarages as $gid) {
                $g = $garages[$gid];
                abort_unless($u->canAccessGarage($g), 422, "{$u->name} n'a pas accès au garage {$g->name}.");
                abort_unless(Permissions::has($u, $g, 'inventory.full.count'), 422, "{$u->name} n'a pas le droit de compter dans un inventaire complet à {$g->name}.");
            }
            if ($neededGarages->isEmpty()) {
                abort_unless($garages->contains(fn ($g) => $u->canAccessGarage($g)), 422, "{$u->name} n'a accès à aucun garage de cet inventaire.");
            }
        }
        $team->update(['name' => $data['name']]);
        $team->members()->sync($users->pluck('id'));
        $team->assignments()->delete();
        foreach ($assignments as $a) {
            $team->assignments()->create($a);
        }
        Activity::log('campaign.team_saved', $c, ['team' => $team->name, 'members' => $users->pluck('name'), 'assignments' => count($assignments)]);
    }

    private function checkResolvable(InventoryCampaign $c): void
    {
        abort_if($c->status !== 'validating', 422, $c->isLocked() ? 'Cet inventaire est validé : les signalements ne se modifient plus.' : 'Les anomalies se signalent après la clôture du comptage.');
    }

    private function resolutionData(Request $request, array $kinds): array
    {
        $allowed = array_values(array_intersect(...array_map(fn ($k) => InventoryAnomaly::OUTCOMES[$k] ?? [], $kinds)));
        $data = $request->validate([
            'outcome' => ['required', Rule::in($allowed)],
            'reference' => 'nullable|string|max:80',
            'comment' => 'nullable|string|max:2000',
            'vehicle_type' => ['nullable', Rule::in(Settings::TYPES)],
        ], ['outcome.in' => 'Ce signalement ne correspond pas à ce type d\'anomalie.']);
        abort_if($data['outcome'] === 'add_to_stock' && empty($data['vehicle_type']), 422, 'Indiquez le type du véhicule à ajouter au stock.');

        return $data;
    }

    private function saveResolution(InventoryAnomaly $a, array $data, int $userId): void
    {
        $before = $a->resolution?->only(['outcome', 'reference', 'comment']);
        $a->resolution()->updateOrCreate([], [
            'outcome' => $data['outcome'], 'reference' => $data['reference'] ?? null, 'comment' => $data['comment'] ?? null,
            'vehicle_type' => $data['vehicle_type'] ?? null, 'user_id' => $userId,
        ]);
        Activity::log('campaign.resolution_saved', InventoryCampaign::find($a->campaign_id), [
            'anomaly_id' => $a->id, 'kind' => $a->kind, 'identifier' => $a->identifier ?? $a->vehicle?->label(), 'before' => $before,
            'outcome' => $data['outcome'], 'reference' => $data['reference'] ?? null,
        ]);
    }

    /** Lit une liste simple : colonnes VIN et/ou Immat, plus une référence (n° d'OR, de contrat). */
    private function readReferenceCsv(string $bytes): array
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $bytes = preg_replace('/^\xEF\xBB\xBF/', '', $bytes);
        $lines = preg_split('/\r\n|\n|\r/', trim($bytes));
        if (count($lines) < 2) {
            return [];
        }
        $sep = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $head = array_map(fn ($h) => Str::of($h)->ascii()->lower()->replaceMatches('/[^a-z0-9]/', '')->toString(), str_getcsv($lines[0], $sep));
        $find = fn (array $names) => collect($head)->search(fn ($h) => in_array($h, $names, true));
        $iVin = $find(['vin', 'numerodeserie', 'chassis', 'nserie', 'numeroserie']);
        $iPlate = $find(['immat', 'immatriculation', 'plaque', 'immatriculations']);
        $iRef = $find(['or', 'nor', 'numeroor', 'reference', 'ref', 'contrat', 'ncontrat', 'numerocontrat', 'dossier']);
        if ($iVin === false && $iPlate === false) {
            return [];
        }
        $rows = [];
        foreach (array_slice($lines, 1, 5000) as $line) {
            $cells = str_getcsv($line, $sep);
            $vin = $iVin !== false ? Vin::normalize($cells[$iVin] ?? '') : null;
            $plate = $iPlate !== false ? PlateReader::normalize($cells[$iPlate] ?? '') : null;
            if (! $vin && ! $plate) {
                continue;
            }
            $rows[] = ['vin' => $vin, 'plate' => $plate, 'reference' => $iRef !== false ? mb_substr(trim($cells[$iRef] ?? ''), 0, 80) ?: null : null];
        }

        return $rows;
    }
}
