<!doctype html>
<html lang="fr"><head><meta charset="utf-8">@include('documents._base')
<style>
  @page { margin: 14mm 14mm 16mm; }
  body { font-size: 10.5pt; }
  h1 { font-size: 20pt; margin: 0 0 1mm; color: #1b6d8f; }
  h2 { font-size: 13pt; color: #1b6d8f; border-bottom: 0.3mm solid #1b6d8f; padding-bottom: 1mm; margin: 6mm 0 2mm; }
  .muted { color: #666; }
  .kpi { width: 100%; margin-top: 4mm; }
  .kpi td { width: 25%; border: 0.3mm solid #d6dde2; padding: 2.5mm; text-align: center; }
  .kpi b { display: block; font-size: 18pt; }
  .list { width: 100%; font-size: 9.5pt; }
  .list th { text-align: left; background: #eef3f6; padding: 1.2mm; }
  .list td { padding: 1.2mm; border-bottom: 0.2mm solid #e3e3e3; vertical-align: top; }
  .open { color: #b3261e; font-weight: bold; }
  .sign { width: 100%; margin-top: 10mm; }
  .sign td { width: 50%; height: 28mm; border: 0.3mm solid #d6dde2; vertical-align: top; padding: 2mm; }
  .reserves { border: 0.3mm solid #e0b000; background: #fff8e1; padding: 2.5mm; margin-top: 3mm; }
</style></head>
<body>
  <h1>Procès-verbal d'inventaire</h1>
  <div><b>{{ $c->name }}</b></div>
  <div class="muted">
    {{ $c->garages->pluck('name')->join(', ') }}
    @if ($c->scheduled_on) · prévu le {{ $c->scheduled_on->format('d/m/Y') }} @endif
  </div>
  <div class="muted" style="margin-top: 2mm">
    Comptage ouvert le {{ $c->counting_started_at?->timezone('Europe/Paris')->format('d/m/Y à H:i') ?? '-' }},
    clôturé le {{ $c->counting_closed_at?->timezone('Europe/Paris')->format('d/m/Y à H:i') ?? '-' }}{{ $c->closer ? ' par '.$c->closer->name : '' }}.
    @if ($c->validated_at)
      Validé le {{ $c->validated_at->timezone('Europe/Paris')->format('d/m/Y à H:i') }} par {{ $c->validator?->name }}{{ $c->with_reserves ? ', avec réserves' : '' }}.
    @else
      <span class="open">Non validé à la date d'édition.</span>
    @endif
  </div>

  <table class="kpi"><tr>
    <td><b>{{ $totals['expected'] }}</b>véhicules attendus</td>
    <td><b>{{ $totals['conform'] }}</b>conformes</td>
    <td><b>{{ $totals['anomalies'] }}</b>anomalies</td>
    <td><b>{{ $totals['unresolved'] }}</b>à signaler</td>
  </tr></table>
  <div class="muted" style="margin-top: 2mm">{{ $totals['seen'] }} véhicules comptés ({{ $totals['reads'] }} lectures de plaque ou de VIN).</div>

  @if ($c->with_reserves && $c->reserves)
    <div class="reserves"><b>Réserves :</b><br>{!! nl2br(e($c->reserves)) !!}</div>
  @endif

  <h2>Équipes</h2>
  <table class="list"><tr><th>Équipe</th><th>Membres</th></tr>
    @foreach ($teams as $t)
      <tr><td>{{ $t->name }}</td><td>{{ $t->members->pluck('name')->join(', ') }}</td></tr>
    @endforeach
  </table>

  <h2>Anomalies</h2>
  @if ($anomalies->isEmpty())
    <div>Aucune anomalie : tous les véhicules attendus ont été comptés au bon endroit.</div>
  @else
    <table class="list">
      <tr><th>Anomalie</th><th>Véhicule</th><th>Garage</th><th>Signalement</th><th>Par</th></tr>
      @foreach ($anomalies as $a)
        <tr>
          <td>{{ $kindLabels[$a->kind] ?? $a->kind }}</td>
          <td>{{ $a->vehicle ? $a->vehicle->label() : $a->identifier }}@if ($a->vehicle)<br><span class="muted">{{ $a->vehicle->plate }} {{ $a->vehicle->vin }}</span>@endif</td>
          <td>{{ $a->garage?->name }}</td>
          <td>
            @if ($a->resolution)
              {{ $outcomeLabels[$a->resolution->outcome] ?? $a->resolution->outcome }}@if ($a->resolution->reference) ({{ $a->resolution->reference }})@endif
              @if ($a->resolution->comment)<br><span class="muted">{{ $a->resolution->comment }}</span>@endif
            @else
              <span class="open">À signaler</span>
            @endif
          </td>
          <td>{{ $a->resolution?->user?->name }}</td>
        </tr>
      @endforeach
    </table>
  @endif

  @if ($remarks->isNotEmpty())
    <h2>Remarques sur l'état des véhicules</h2>
    <table class="list">
      <tr><th>Véhicule</th><th>Garage</th><th>Remarque</th><th>Par</th><th>Le</th></tr>
      @foreach ($remarks as $r)
        <tr>
          <td>{{ $r->vehicle ? $r->vehicle->label() : $r->identifier }}@if ($r->vehicle)<br><span class="muted">{{ $r->vehicle->plate }} {{ $r->vehicle->vin }}</span>@endif</td>
          <td>{{ $r->garage?->name }}</td>
          <td>{{ $r->summary() }}@if ($r->photo_path) <span class="muted">(photo)</span>@endif</td>
          <td>{{ $r->user?->name }}</td>
          <td>{{ $r->noted_at?->format('d/m/Y H:i') }}</td>
        </tr>
      @endforeach
    </table>
  @endif

  <table class="sign"><tr>
    <td>Le responsable de l'inventaire<br><span class="muted">{{ $c->validator?->name }}</span></td>
    <td>La direction</td>
  </tr></table>
</body></html>
