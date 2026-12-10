<script setup lang="ts">
// Suivi du comptage en direct : avancement par garage et par type, activité des équipes, dernières lectures.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { get, errorMessage } from '../../api'
import type { Campaign, CampaignProgress } from '../../types'

const props = defineProps<{ campaign: Campaign }>()
const data = ref<CampaignProgress | null>(null)
const error = ref('')
const ZONE = {
  todo: { label: 'Pas commencée', pill: '' },
  running: { label: 'Comptage en cours', pill: 'blue' },
  done: { label: 'Terminée', pill: 'green' },
} as const
const zonesDone = computed(() => data.value?.zones.filter((z) => z.state === 'done').length ?? 0)
const live = computed(() => props.campaign.status === 'counting')

async function load() {
  try {
    data.value = await get<CampaignProgress>(`/campaigns/${props.campaign.id}/progress`)
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  load()
  // Rafraîchi toutes les 15 s pendant le comptage, si l'onglet est visible.
  timer = setInterval(() => {
    if (live.value && document.visibilityState === 'visible') load()
  }, 15000)
})
onBeforeUnmount(() => clearInterval(timer))

const pct = (a: number, b: number) => (b ? Math.round((a / b) * 100) : 0)
const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '–')
</script>

<template>
  <div class="col" style="gap: 18px">
    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>
    <p v-if="!data && !error" class="muted">Chargement…</p>
    <template v-if="data">
      <section class="card">
        <div class="row between">
          <h2>Avancement</h2>
          <span class="small muted">{{ live ? 'Mis à jour toutes les 15 secondes' : 'Comptage clôturé' }} · <button type="button" class="btn-link" @click="load">Actualiser maintenant</button></span>
        </div>
        <div class="kpis">
          <div><span class="big">{{ data.seen }}</span><span class="muted">comptés sur {{ data.expected }} attendus ({{ pct(data.seen, data.expected) }} %)</span></div>
          <div><span class="big">{{ data.expected - data.seen }}</span><span class="muted">{{ live ? 'restent à compter' : 'non comptés' }}</span></div>
          <div><span class="big">{{ data.unknown_reads }}</span><span class="muted">hors stock (comptés mais pas attendus)</span></div>
        </div>
        <div class="bar" role="progressbar" :aria-valuenow="pct(data.seen, data.expected)" aria-valuemin="0" aria-valuemax="100"><span :style="{ width: `${pct(data.seen, data.expected)}%` }" /></div>
      </section>

      <section class="card">
        <h2>Par garage</h2>
        <table class="t">
          <thead><tr><th>Garage</th><th class="r">Attendus</th><th class="r">Comptés sur place</th><th class="r">Comptés sur un autre site</th><th>Par type</th></tr></thead>
          <tbody>
            <tr v-for="g in data.garages" :key="g.id">
              <td style="font-weight: 500">{{ g.name }}</td>
              <td class="r">{{ g.expected }}</td>
              <td class="r">{{ g.seen }} <span class="small muted">({{ pct(g.seen, g.expected) }} %)</span></td>
              <td class="r">{{ g.seen_elsewhere || '–' }}</td>
              <td class="small">
                <span v-for="(v, t) in g.by_type" :key="t" style="margin-right: 12px"><span class="vt">{{ t }}</span> {{ v.seen }}/{{ v.expected }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section class="card">
        <div class="row between">
          <h2>Zones et équipes</h2>
          <span v-if="data.zones.length" class="small muted">{{ zonesDone }} sur {{ data.zones.length }} terminée{{ zonesDone > 1 ? 's' : '' }}</span>
        </div>
        <p v-if="!data.zones.length" class="muted small" style="margin: 0">Aucune équipe pour l'instant. Créez les équipes dans l'étape Préparation.</p>
        <table v-else class="t">
          <thead><tr><th>Zone</th><th>Équipe</th><th>État</th><th class="r">Lectures</th><th>Dernière lecture</th></tr></thead>
          <tbody>
            <tr v-for="(z, i) in data.zones" :key="i">
              <td style="font-weight: 500">{{ z.label }}<span v-if="data.garages.length > 1 && z.garage" class="small muted" style="font-weight: 400"> · {{ z.garage }}</span></td>
              <td class="soft">{{ z.team ?? '–' }}</td>
              <td><span class="cpill" :class="ZONE[z.state].pill">{{ ZONE[z.state].label }}</span></td>
              <td class="r">{{ z.reads || '–' }}</td>
              <td>{{ time(z.last_read_at) }}</td>
            </tr>
          </tbody>
        </table>
        <p class="small muted" style="margin: 0">Une lecture, c'est une plaque ou un VIN lu par l'application. Une zone est terminée quand l'équipe l'a indiqué dans l'application.</p>
      </section>

      <section class="card">
        <h2>Dernières lectures</h2>
        <p v-if="!data.recent.length" class="muted small" style="margin: 0">Aucune lecture pour l'instant. Elles apparaissent ici dès qu'une équipe commence à compter.</p>
        <table v-else class="t">
          <thead><tr><th>Heure</th><th>Plaque ou VIN lu</th><th>Véhicule</th><th>Zone</th><th>Par</th></tr></thead>
          <tbody>
            <tr v-for="r in data.recent" :key="r.id">
              <td>{{ time(r.read_at) }}<span v-if="r.late" class="small" style="color: var(--amber-ink)"> reçue après la clôture</span></td>
              <td class="small">{{ r.kind === 'vin' ? 'VIN' : 'Plaque' }} {{ r.identifier }}</td>
              <td>{{ r.vehicle ? r.vehicle.label : 'Hors stock' }} <span v-if="r.vehicle" class="vt">{{ r.vehicle.type }}</span></td>
              <td class="soft small">{{ [r.garage, r.location, r.zone].filter(Boolean).join(' · ') }}</td>
              <td class="soft">{{ r.user }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>

<style scoped>
.kpis {
  display: flex;
  gap: 32px;
  flex-wrap: wrap;
}
.kpis div {
  display: flex;
  flex-direction: column;
}
.big {
  font-size: 28px;
  font-weight: 650;
}
.bar {
  height: 8px;
  border-radius: 999px;
  background: #eee;
  overflow: hidden;
}
.bar span {
  display: block;
  height: 100%;
  background: #1e7a50;
}
</style>
