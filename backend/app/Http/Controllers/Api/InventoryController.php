<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ReadInventoryFrame;
use App\Models\Inventory;
use App\Models\InventoryCampaign;
use App\Models\InventoryLocation;
use App\Models\InventoryRead;
use App\Models\InventoryZone;
use App\Services\Access\Permissions;
use App\Services\Inventory\CampaignService;
use App\Services\Vehicle\Vin;
use App\Support\Activity;
use App\Services\Imaging;
use App\Services\Vehicle\InventoryMatcher;
use App\Models\VehicleRemark;
use App\Services\Vehicle\PlateReader;
use App\Services\Vehicle\Sightings;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use App\Support\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Inventaire du parc depuis l'appli : on envoie des images au fil du tour, le serveur y lit les plaques. */
class InventoryController extends Controller
{
    private const MAX_FRAMES = 900;

    public function index()
    {
        $latest = Sightings::latest($this->garage()->id);

        return ['data' => Inventory::where('garage_id', $this->garage()->id)->whereNull('campaign_id')->with('user', 'garage', 'location')->latest()->latest('id')->limit(30)->get()->map(fn (Inventory $i) => $i->summary($latest))->values()];
    }

    /**
     * Commence un tour. Sans campagne : inventaire simple (droit inventory.simple).
     * Avec campagne : tour d'une équipe dans une zone (droit inventory.full.count, comptage ouvert).
     */
    public function store(Request $request)
    {
        $g = $this->garage();
        $data = $request->validate([
            'location_id' => ['nullable', 'integer'],
            'zone_id' => ['nullable', 'integer'],
            'campaign_id' => ['nullable', 'integer'],
        ]);
        $location = isset($data['location_id']) ? InventoryLocation::visibleFrom($g)->find($data['location_id']) : null;
        abort_if(isset($data['location_id']) && ! $location, 422, 'Lieu inconnu.');
        $zone = isset($data['zone_id']) ? InventoryZone::find($data['zone_id']) : null;
        if (isset($data['zone_id'])) {
            abort_if(! $zone || ! InventoryLocation::visibleFrom($g)->whereKey($zone->location_id)->exists(), 422, 'Zone inconnue.');
            $location ??= $zone->location;
            abort_if($location->id !== $zone->location_id, 422, "Cette zone n'appartient pas à ce lieu.");
        }
        $teamId = null;
        if (isset($data['campaign_id'])) {
            $campaign = InventoryCampaign::whereHas('garages', fn ($q) => $q->whereKey($g->id))->find($data['campaign_id']);
            abort_if(! $campaign, 422, 'Inventaire complet inconnu pour ce garage.');
            abort_unless(Permissions::has($request->user(), $g, 'inventory.full.count'), 403, 'Votre compte ne permet pas de compter dans un inventaire complet.');
            abort_if($campaign->status !== 'counting', 422, "Le comptage de cet inventaire n'est pas ouvert.");
            $team = $campaign->teams()->whereHas('members', fn ($q) => $q->whereKey($request->user()->id))->first();
            abort_if(! $team && ! Permissions::has($request->user(), $g, 'inventory.full.manage'), 403, "Vous ne faites partie d'aucune équipe de cet inventaire.");
            $teamId = $team?->id;
        } else {
            abort_unless(Permissions::has($request->user(), $g, 'inventory.simple'), 403, "L'inventaire simple n'est pas ouvert pour votre compte ou pour ce garage.");
        }
        $inv = Inventory::create([
            'garage_id' => $g->id, 'user_id' => $request->user()->id, 'status' => 'running',
            'location_id' => $location?->id, 'zone_id' => $zone?->id, 'campaign_id' => $data['campaign_id'] ?? null, 'team_id' => $teamId,
        ]);
        Activity::log('inventory.started', $inv, array_filter(['location' => $location?->name, 'zone' => $zone?->name, 'campaign_id' => $inv->campaign_id]));

        return response()->json($inv->load('garage', 'location', 'zone')->toApi(), 201);
    }

    public function show(int $id)
    {
        return $this->find($id)->toApi();
    }

    public function frame(Request $request, int $id, InventoryMatcher $matcher)
    {
        $inv = $this->find($id);
        abort_if($inv->status !== 'running', 422, 'Cet inventaire est terminé : vous ne pouvez plus y ajouter d\'images.');
        abort_if($inv->frames()->count() >= self::MAX_FRAMES, 422, "Cet inventaire a atteint le nombre maximum d'images.");
        $data = $request->validate(['file' => 'required|file|image|max:15360', 'plate' => 'nullable|string|max:20']);
        $img = Imaging::fit(Imaging::load($request->file('file')->get()), 1600);
        $path = "garages/{$inv->garage_id}/inventories/{$inv->id}/".Str::uuid().'.jpg';
        Media::put($path, Imaging::jpeg($img, 80));
        // Plaque déjà lue par le téléphone : la photo sert seulement de preuve, pas de lecture par l'IA.
        $plate = isset($data['plate']) ? PlateReader::normalize($data['plate']) : null;
        $frame = $inv->frames()->create(['path' => $path, 'status' => $plate ? 'done' : 'pending']);
        if ($plate) {
            $existing = $inv->plates()->where('plate', $plate)->first();
            $existing ? $existing->update(['frame_id' => $frame->id, 'seen_at' => now()]) : $matcher->record($inv, $frame, [['plate' => $plate, 'confidence' => 'high', 'seen' => 1]]);
        } else {
            ReadInventoryFrame::dispatch($frame->id);
        }

        Activity::log('inventory.frame', $inv, array_filter(['plate' => $plate]));

        return response()->json(['frame_id' => $frame->id] + $inv->summary(), 201);
    }

    /** Plaques lues par le téléphone lui-même (lecture sur l'appareil) : seulement les numéros, sans image. */
    public function reads(Request $request, int $id, InventoryMatcher $matcher)
    {
        $inv = $this->find($id);
        abort_if($inv->status !== 'running', 422, 'Cet inventaire est terminé : vous ne pouvez plus le modifier.');
        abort_if($inv->campaign && $inv->campaign->isLocked(), 422, 'Cet inventaire complet est validé : il ne reçoit plus de lectures.');
        $data = $request->validate([
            'plates' => 'required|array|min:1|max:200',
            'plates.*.plate' => 'nullable|string|max:20|required_without:plates.*.vin',
            'plates.*.vin' => 'nullable|string|max:20',
            'plates.*.seen' => 'nullable|integer|min:1|max:10000',
            'plates.*.lat' => 'nullable|numeric|between:-90,90',
            'plates.*.lng' => 'nullable|numeric|between:-180,180',
            // Heure de la lecture sur le téléphone : elle peut être envoyée plus tard, quand le réseau revient.
            'plates.*.at' => 'nullable|date',
            'device' => 'nullable|string|max:80',
        ]);
        $found = [];
        $rejected = [];
        foreach ($data['plates'] as $p) {
            // VIN et plaque peuvent arriver ensemble (même scan) : la plaque est gardée pour repérer une discordance.
            $vin = isset($p['vin']) ? Vin::normalize($p['vin']) : null;
            $plate = isset($p['plate']) ? PlateReader::normalize($p['plate']) : null;
            if (isset($p['plate']) && ! $plate && Vin::looksLike($p['plate'])) {
                $vin ??= Vin::normalize($p['plate']);
            }
            if (! $vin && ! $plate) {
                $rejected[] = $p['vin'] ?? $p['plate'] ?? '';

                continue;
            }
            $seen = (int) ($p['seen'] ?? 1);
            // Lue au moins deux fois sur le téléphone : on la considère comme nette.
            // Une horloge de téléphone en avance ne doit pas l'emporter sur les lectures suivantes.
            $at = isset($p['at']) ? Carbon::parse($p['at'])->min(now()) : now();
            $base = ['confidence' => $seen >= 2 || $vin ? 'high' : 'low', 'seen' => $seen, 'lat' => $p['lat'] ?? null, 'lng' => $p['lng'] ?? null, 'at' => $at];
            if ($plate) {
                $found[] = $base + ['plate' => $plate];
            }
            if ($vin) {
                $found[] = $base + ['vin' => $vin, 'paired' => $plate];
            }
        }
        $matcher->record($inv, null, $found, $request->user()->id, $data['device'] ?? null);
        Activity::log('inventory.reads', $inv, ['count' => count($found), 'identifiers' => array_values(array_map(fn ($f) => $f['vin'] ?? $f['plate'], $found))]);
        // Lectures arrivées après la clôture (téléphone resté hors réseau) : les anomalies sont recalculées.
        if ($inv->campaign?->status === 'validating') {
            app(CampaignService::class)->reconcile($inv->campaign);
        }

        return $inv->summary() + ['rejected' => $rejected];
    }

    /**
     * Remarque sur l'état d'un véhicule lu pendant ce tour (pare-brise cassé, pneu crevé…), avec une photo facultative.
     * Envoyée par le téléphone, éventuellement plus tard (réseau coupé) : `uid` évite les doublons.
     */
    public function remark(Request $request, int $id)
    {
        $inv = $this->find($id);
        abort_if($inv->campaign && $inv->campaign->isLocked(), 422, 'Cet inventaire complet est validé : il ne reçoit plus de remarques.');
        // Envoi avec photo (formulaire) : les choix arrivent séparés par des virgules.
        if (is_string($request->input('tags'))) {
            $request->merge(['tags' => array_values(array_filter(explode(',', $request->input('tags'))))]);
        }
        $data = $request->validate([
            'uid' => 'required|string|max:64',
            'identifier' => 'required|string|max:20',
            'tags' => 'nullable|array|max:10',
            'tags.*' => ['string', Rule::in(array_keys(VehicleRemark::TAGS))],
            'text' => 'nullable|string|max:1000',
            'at' => 'nullable|date',
            'file' => 'nullable|file|image|max:15360',
        ]);
        $text = trim((string) ($data['text'] ?? ''));
        abort_if(! ($data['tags'] ?? []) && $text === '', 422, 'Choisissez un problème ou écrivez une remarque.');
        $existing = VehicleRemark::where('uid', $data['uid'])->first();
        if ($existing) {
            abort_unless($existing->inventory_id === $inv->id, 422, 'Remarque déjà enregistrée ailleurs.');

            return response()->json($existing->load('vehicle', 'user', 'garage', 'location', 'zone', 'campaign')->toApi());
        }
        $raw = strtoupper(trim($data['identifier']));
        $vin = Vin::normalize($raw);
        $plate = $vin ? null : PlateReader::normalize($raw);
        $identifier = $vin ?? $plate ?? $raw;
        // Véhicule : celui rapproché de cette lecture sur le tour, sinon une voiture connue avec ce numéro.
        $vehicleId = $inv->plates()->where('plate', $identifier)->whereNotNull('vehicle_id')->value('vehicle_id')
            ?? $inv->candidateVehicles()->first(fn ($v) => ($plate && $v->plate === $plate) || ($vin && $v->vin === $vin))?->id;
        $path = null;
        if ($request->hasFile('file')) {
            $img = Imaging::fit(Imaging::load($request->file('file')->get()), 1600);
            $path = "garages/{$inv->garage_id}/remarks/".Str::uuid().'.jpg';
            Media::put($path, Imaging::jpeg($img, 80));
        }
        $tags = array_values(array_intersect(array_keys(VehicleRemark::TAGS), $data['tags'] ?? []));
        $r = VehicleRemark::create([
            'uid' => $data['uid'], 'garage_id' => $inv->garage_id, 'vehicle_id' => $vehicleId, 'inventory_id' => $inv->id,
            'campaign_id' => $inv->campaign_id, 'location_id' => $inv->location_id, 'zone_id' => $inv->zone_id, 'user_id' => $request->user()->id,
            'identifier' => $identifier, 'tags' => $tags ?: null, 'text' => $text !== '' ? $text : null, 'photo_path' => $path,
            'noted_at' => isset($data['at']) ? Carbon::parse($data['at'])->min(now()) : now(),
        ]);
        Activity::log('inventory.remark', $inv, ['identifier' => $identifier, 'remark' => $r->summary()]);

        return response()->json($r->load('vehicle', 'user', 'garage', 'location', 'zone', 'campaign')->toApi(), 201);
    }

    public function finish(int $id)
    {
        $inv = $this->find($id);
        if ($inv->status === 'running') {
            $inv->update(['status' => 'done', 'finished_at' => now()]);
            Activity::log('inventory.finished', $inv);
        }

        return $inv->toApi();
    }

    /** Écarter une plaque mal lue, ou la rattacher à la main à une voiture du parc. */
    public function plate(Request $request, int $id, int $plateId)
    {
        $inv = $this->find($id);
        $p = $inv->plates()->findOrFail($plateId);
        $data = $request->validate([
            'dismissed' => 'sometimes|boolean',
            'vehicle_id' => ['sometimes', 'nullable', 'integer', fn ($a, $v, $fail) => $v && ! $this->garage()->vehicles()->whereKey($v)->exists() ? $fail('Voiture inconnue.') : null],
        ]);
        $before = $p->only(array_keys($data));
        $p->update($data);
        if (array_key_exists('vehicle_id', $data)) {
            // Les lectures suivent le rattachement corrigé à la main.
            InventoryRead::where('inventory_plate_id', $p->id)->update(['vehicle_id' => $data['vehicle_id']]);
        }
        Activity::log('inventory.plate_updated', $inv, ['plate' => $p->plate, 'changes' => Activity::diff($before, $data)]);

        return $inv->toApi();
    }

    private function find(int $id): Inventory
    {
        return Inventory::where('garage_id', $this->garage()->id)->with('garage', 'user', 'location', 'zone')->findOrFail($id);
    }
}
