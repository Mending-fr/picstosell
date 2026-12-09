<script setup lang="ts">
// Liste du stock attendu d'un inventaire complet, avec la dernière lecture de chaque véhicule.
import { onMounted, ref, watch } from 'vue'
import { get, errorMessage } from '../../api'
import type { Campaign, VehicleType } from '../../types'

const props = defineProps<{ campaign: Campaign }>()

interface Row {
  vehicle_id: number
  type: VehicleType
  garage: string | null
  plate: string | null
  vin: string | null
  label: string | null
  dms_dossier: string | null
  dms_location: string | null
  last_read: { at: string; user: string | null; garage: string | null; location: string | null; zone: string | null } | null
}
const rows = ref<Row[] | null>(null)
const error = ref('')
const f = ref({ garage_id: '' as number | '', type: '' as VehicleType | '', seen: '' as '' | 'yes' | 'no', q: '' })

async function load() {
  error.value = ''
  const q = new URLSearchParams()
  if (f.value.garage_id) q.set('garage_id', String(f.value.garage_id))
  if (f.value.type) q.set('type', f.value.type)
  if (f.value.seen) q.set('seen', f.value.seen)
  if (f.value.q.trim()) q.set('q', f.value.q.trim())
  try {
    rows.value = (await get<{ data: Row[] }>(`/campaigns/${props.campaign.id}/expected?${q}`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
let t: ReturnType<typeof setTimeout> | undefined
watch(f, () => {
  clearTimeout(t)
  t = setTimeout(load, 250)
}, { deep: true })
const fmt = (iso: string) => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })
</script>

<template>
  <div class="col" style="gap: 10px">
    <div class="row" style="gap: 8px">
      <input v-model="f.q" class="f f-sm" style="max-width: 220px" placeholder="Plaque, VIN, dossier…" aria-label="Rechercher" />
      <select v-if="campaign.garages.length > 1" v-model="f.garage_id" class="f f-sm" style="width: auto" aria-label="Garage">
        <option value="">Tous les garages</option>
        <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
      </select>
      <select v-model="f.type" class="f f-sm" style="width: auto" aria-label="Type">
        <option value="">Tous les types</option>
        <option v-for="ty in ['VN', 'VO', 'VR', 'VD']" :key="ty" :value="ty">{{ ty }}</option>
      </select>
      <select v-if="campaign.status !== 'draft'" v-model="f.seen" class="f f-sm" style="width: auto" aria-label="Lu ou non">
        <option value="">Lus et non lus</option>
        <option value="yes">Lus</option>
        <option value="no">Pas encore lus</option>
      </select>
      <span class="small muted">{{ rows?.length ?? '' }} véhicule(s)</span>
    </div>
    <p v-if="error" class="alert alert-error">{{ error }}</p>
    <div class="table-wrap" style="max-height: 60vh; overflow: auto">
      <table class="t">
        <thead><tr><th>Type</th><th>Véhicule</th><th>Plaque</th><th>VIN</th><th>Dossier</th><th>Garage</th><th>Lieu DMS</th><th>Dernière lecture</th></tr></thead>
        <tbody>
          <tr v-for="r in rows ?? []" :key="r.vehicle_id">
            <td><span class="vt">{{ r.type }}</span></td>
            <td>{{ r.label }}</td>
            <td>{{ r.plate ?? '–' }}</td>
            <td class="small">{{ r.vin ?? '–' }}</td>
            <td>{{ r.dms_dossier ?? '–' }}</td>
            <td class="soft">{{ r.garage }}</td>
            <td class="soft">{{ r.dms_location ?? '–' }}</td>
            <td class="small">
              <template v-if="r.last_read">{{ fmt(r.last_read.at) }} · {{ r.last_read.user }}<br /><span class="muted">{{ [r.last_read.garage, r.last_read.location, r.last_read.zone].filter(Boolean).join(' · ') }}</span></template>
              <span v-else class="muted">Pas lu</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
