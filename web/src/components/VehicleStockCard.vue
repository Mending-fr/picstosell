<script setup lang="ts">
// Carte « Stock et inventaire » de la fiche voiture : type (VN, VO, VR, VD), présence au showroom,
// données du DMS et historique (journal et lectures d'inventaire).
import { computed, ref } from 'vue'
import { get, post, errorMessage } from '../api'
import { can, session, toast } from '../session'
import { TYPE_LABEL } from '../team'
import AppModal from './AppModal.vue'
import type { Vehicle, VehicleType } from '../types'

const props = defineProps<{ vehicle: Vehicle }>()
const emit = defineEmits<{ changed: [v: Vehicle] }>()

const types = computed(() => session.context?.types ?? [])
const busy = ref(false)

async function setType(t: VehicleType) {
  if (t === props.vehicle.type) return
  if (!window.confirm(`Passer ce véhicule en ${TYPE_LABEL[t]} ? Le changement est enregistré dans l'historique.`)) return
  busy.value = true
  try {
    emit('changed', await post<Vehicle>(`/vehicles/${props.vehicle.id}/type`, { type: t }))
    toast(`Type changé : ${TYPE_LABEL[t]}.`)
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

async function setShowroom(on: boolean) {
  const msg = on ? 'Ajouter ce véhicule au showroom ? Il passe dans le circuit photo puis peut être mis en ligne.' : "Retirer ce véhicule du showroom ? Son annonce est retirée du site ; il reste dans le stock et l'inventaire."
  if (!window.confirm(msg)) return
  busy.value = true
  try {
    emit('changed', await post<Vehicle>(`/vehicles/${props.vehicle.id}/showroom`, { in_showroom: on }))
    toast(on ? 'Ajouté au showroom.' : 'Retiré du showroom.')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

// ---------- historique ----------
interface LogEntry { id: number; action: string; label: string; user: string | null; data: Record<string, unknown> | null; created_at: string }
interface ReadEntry { id: number; identifier: string; kind: string; user: string | null; garage: string | null; location: string | null; zone: string | null; read_at: string; late: boolean }
const historyOpen = ref(false)
const history = ref<{ activity: LogEntry[]; reads: ReadEntry[] } | null>(null)
const historyError = ref('')
async function openHistory() {
  historyOpen.value = true
  historyError.value = ''
  try {
    history.value = await get(`/vehicles/${props.vehicle.id}/timeline`)
  } catch (e) {
    historyError.value = errorMessage(e)
  }
}
const events = computed(() => {
  const h = history.value
  if (!h) return []
  const list = [
    ...h.activity.map((a) => ({ key: `a${a.id}`, at: a.created_at, title: a.label, who: a.user, detail: detailOf(a) })),
    ...h.reads.map((r) => ({
      key: `r${r.id}`,
      at: r.read_at,
      title: `Lu à l'inventaire (${r.kind === 'vin' ? 'VIN' : 'plaque'})`,
      who: r.user,
      detail: [r.garage, r.location, r.zone].filter(Boolean).join(' · ') + (r.late ? ' · après la clôture' : ''),
    })),
  ]
  return list.sort((a, b) => b.at.localeCompare(a.at))
})
function detailOf(a: LogEntry): string {
  const d = a.data ?? {}
  if (a.action === 'vehicle.type_changed') return `${d.from} → ${d.to}${d.source === 'import' ? ' (import du stock)' : ''}`
  return ''
}
const fmt = (iso: string) => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })
</script>

<template>
  <section class="card" aria-labelledby="st-t">
    <div class="row between">
      <h2 id="st-t">Stock et inventaire</h2>
      <button type="button" class="btn-link" @click="openHistory">Historique</button>
    </div>
    <label class="lbl">
      Type de véhicule
      <select class="f" :value="vehicle.type" :disabled="busy || !can('vehicles.change_type')" @change="setType(($event.target as HTMLSelectElement).value as VehicleType)">
        <option v-if="!types.some((t) => t.key === vehicle.type)" :value="vehicle.type">{{ TYPE_LABEL[vehicle.type] }}</option>
        <option v-for="t in types" :key="t.key" :value="t.key">{{ TYPE_LABEL[t.key] }}</option>
      </select>
      <span v-if="!can('vehicles.change_type')" class="muted small">Votre compte ne permet pas de changer le type.</span>
    </label>
    <div class="row between" style="gap: 8px">
      <span>{{ vehicle.in_showroom ? 'Au showroom' : 'Hors showroom (stock seulement)' }}</span>
      <button v-if="can('vehicles.showroom')" type="button" class="btn btn-sm" :disabled="busy" @click="setShowroom(!vehicle.in_showroom)">
        {{ vehicle.in_showroom ? 'Retirer' : 'Ajouter au showroom' }}
      </button>
    </div>
    <dl v-if="vehicle.dms_dossier || vehicle.dms_location || vehicle.vin" class="dl">
      <template v-if="vehicle.vin"><dt>VIN</dt><dd class="mono">{{ vehicle.vin }}</dd></template>
      <template v-if="vehicle.dms_dossier"><dt>Dossier DMS</dt><dd>{{ vehicle.dms_dossier }}</dd></template>
      <template v-if="vehicle.dms_location"><dt>Lieu DMS</dt><dd>{{ vehicle.dms_location }}</dd></template>
      <template v-if="vehicle.dms_seen_at"><dt>Dernier import</dt><dd>{{ fmt(vehicle.dms_seen_at) }}</dd></template>
    </dl>
  </section>

  <AppModal v-if="historyOpen" title="Historique du véhicule" wide @close="historyOpen = false">
    <p v-if="historyError" class="alert alert-error">{{ historyError }}</p>
    <p v-else-if="!history" class="muted">Chargement…</p>
    <p v-else-if="!events.length" class="muted">Rien pour l'instant.</p>
    <ol v-else class="tl">
      <li v-for="e in events" :key="e.key">
        <span class="muted small">{{ fmt(e.at) }}</span>
        <span><strong>{{ e.title }}</strong><span v-if="e.who" class="muted"> · {{ e.who }}</span></span>
        <span v-if="e.detail" class="small">{{ e.detail }}</span>
      </li>
    </ol>
    <template #footer>
      <button type="button" class="btn" @click="historyOpen = false">Fermer</button>
    </template>
  </AppModal>
</template>

<style scoped>
.dl {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: 4px 12px;
  margin: 0;
  font-size: 13px;
}
.dl dt {
  color: #616161;
}
.dl dd {
  margin: 0;
  word-break: break-all;
}
.mono {
  font-family: ui-monospace, monospace;
}
.tl {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.tl li {
  display: flex;
  flex-direction: column;
  gap: 2px;
  border-left: 2px solid #e3e3e3;
  padding-left: 12px;
}
</style>
