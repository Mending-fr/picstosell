<?php

namespace App\Http\Controllers\Api;

use App\Models\Backdrop;
use App\Models\Photo;
use App\Models\Render;
use App\Services\RenderLauncher;
use App\Support\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Choix du décor par le garage, et essai d'un décor sur une photo déjà envoyée. */
class BackdropChoiceController extends Controller
{
    public function index()
    {
        $g = $this->garage();
        $g->ensureShowroom();
        $shot = $g->showrooms()->first()?->shots()->first();

        return [
            'selected' => $g->backdrop()['key'],
            'chosen' => $g->settings['backdrop'] ?? null,
            'own' => ['shot_id' => $shot?->id, 'image_url' => Media::url($shot?->image_path)],
            'library' => Backdrop::orderByDesc('is_default')->orderBy('name')->get()->map->toApi()->values(),
            'redo' => $this->redoState(),
        ];
    }

    public function choose(Request $request)
    {
        $data = $request->validate(['backdrop' => 'required|string|max:20']);
        $this->check($data['backdrop']);
        $g = $this->garage();
        $g->settings = array_merge($g->settings ?? [], ['backdrop' => $data['backdrop']]);
        $g->save();

        return $this->index();
    }

    /** Photos extérieures récentes du garage, pour choisir celle de l'essai. */
    public function photos()
    {
        $photos = Photo::with('vehicle')
            ->whereHas('vehicle', fn ($q) => $q->where('garage_id', $this->garage()->id))
            ->where('kind', 'exterior')->latest('id')->limit(24)->get();

        return ['data' => $photos->map(fn (Photo $p) => [
            'id' => $p->id,
            'thumb_url' => Media::url($p->thumb_path ?? $p->path),
            'label' => $p->displayLabel(),
            'vehicle' => trim($p->vehicle->label().' '.$p->vehicle->plate),
        ])->values()];
    }

    public function test(Request $request)
    {
        $data = $request->validate(['photo_id' => 'required|integer', 'backdrop' => 'required|string|max:20']);
        $this->check($data['backdrop']);
        $photo = Photo::whereHas('vehicle', fn ($q) => $q->where('garage_id', $this->garage()->id))->findOrFail($data['photo_id']);

        return response()->json(RenderLauncher::launch($photo, testBackdrop: $data['backdrop'])->fresh()->toApi(), 201);
    }

    public function show(int $id)
    {
        $r = Render::where('is_test', true)->whereHas('vehicle', fn ($q) => $q->where('garage_id', $this->garage()->id))->findOrFail($id);

        return $r->toApi() + ['source_url' => Media::url($r->photo?->path)];
    }

    /**
     * Refaire toutes les photos du parc avec le décor choisi (nouveau décor, décor d'une offre…).
     * Les annonces en ligne gardent leurs photos actuelles jusqu'à ce que les nouvelles soient prêtes.
     */
    public function redo()
    {
        $g = $this->garage();
        abort_if($this->redoState()['running'] > 0, 422, 'Des photos sont déjà en train d\'être refaites. Attendez la fin avant de relancer.');
        $todo = $this->redoCandidates();
        abort_if($todo->isEmpty(), 422, 'Aucune photo à refaire pour le moment.');
        $batch = (string) Str::uuid();
        foreach ($todo as [$photo, $render]) {
            RenderLauncher::launch($photo, attempt: $render->attempt + 1, batch: $batch);
        }
        $g->settings = array_merge($g->settings ?? [], ['redo' => ['batch' => $batch, 'at' => now()->toIso8601String(), 'backdrop' => $g->backdrop()['key']]]);
        $g->save();
        $todo->map(fn ($t) => $t[0]->vehicle)->unique('id')->each->refreshStatus();

        return $this->index();
    }

    /** Valider d'un coup les photos refaites qui attendent une validation. */
    public function approveRedo()
    {
        $batch = $this->garage()->settings['redo']['batch'] ?? null;
        abort_unless($batch, 422, 'Aucune photo refaite à valider.');
        $renders = $this->batchRenders($batch)->where('status', 'to_review')->whereNotNull('output_path')->with('vehicle')->get();
        foreach ($renders as $r) {
            $r->update(['status' => 'approved', 'rating' => $r->rating ?? 'publishable']);
        }
        $renders->map->vehicle->filter()->unique('id')->each->refreshStatus();

        return $this->index();
    }

    /**
     * Photos extérieures des voitures du parc déjà passées dans le décor, hors rendu en cours
     * et hors photos que le garage a préféré garder telles quelles.
     *
     * @return \Illuminate\Support\Collection<int, array{0: Photo, 1: Render}>
     */
    private function redoCandidates()
    {
        $vehicles = $this->garage()->vehicles()->whereNotIn('status', ['sold', 'archived'])->with(['photos', 'renders'])->get();
        $out = collect();
        foreach ($vehicles as $v) {
            $latest = $v->latestRendersByPhoto();
            foreach ($v->photos->where('kind', 'exterior') as $photo) {
                $r = $latest[$photo->id] ?? null;
                if ($r && in_array($r->status, ['approved', 'to_review', 'failed'], true)) {
                    $photo->setRelation('vehicle', $v);
                    $out->push([$photo, $r]);
                }
            }
        }

        return $out;
    }

    private function batchRenders(string $batch)
    {
        return Render::where('batch', $batch)->whereHas('vehicle', fn ($q) => $q->where('garage_id', $this->garage()->id));
    }

    /** Ce qu'une reprise toucherait, et l'avancement de la dernière reprise lancée. */
    private function redoState(): array
    {
        $todo = $this->redoCandidates();
        $last = $this->garage()->settings['redo'] ?? null;
        $counts = $last ? $this->batchRenders($last['batch'])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') : collect();
        $running = (int) ($counts['pending'] ?? 0) + (int) ($counts['processing'] ?? 0);

        return [
            'photos' => $todo->count(),
            'vehicles' => $todo->map(fn ($t) => $t[0]->vehicle_id)->unique()->count(),
            'running' => $running,
            'last' => $last && $counts->isNotEmpty() ? [
                'at' => $last['at'],
                'total' => (int) $counts->sum(),
                'done' => (int) $counts->sum() - $running,
                'to_review' => (int) ($counts['to_review'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ] : null,
        ];
    }

    private function check(string $choice): void
    {
        $ok = $choice === 'own' || (str_starts_with($choice, 'lib:') && Backdrop::whereKey((int) substr($choice, 4))->exists());
        if (! $ok) {
            throw ValidationException::withMessages(['backdrop' => "Ce décor n'existe pas."]);
        }
    }
}
