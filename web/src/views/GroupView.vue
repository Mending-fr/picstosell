<script setup lang="ts">
// Page de l'administrateur du groupe : activités par défaut, réglages garage par garage,
// et accès des personnes aux autres garages du groupe (renforts d'inventaire, responsables multi-sites).
import { computed, onMounted, ref } from 'vue'
import { get, patch, put, errorMessage } from '../api'
import { loadContext, toast } from '../session'
import { TYPE_LABEL } from '../team'
import type { ModuleSettings, Perm, User, VehicleType } from '../types'

type Source = 'garage' | 'group' | 'platform'
interface Detail {
  inventory_simple: { value: boolean; source: Source }
  inventory_full: { value: boolean; source: Source }
  vehicle_types: { value: VehicleType[]; source: Source }
}
interface GroupData {
  group: { id: number; name: string }
  defaults: ModuleSettings
  garages: { id: number; name: string; settings: Detail }[]
}
type Member = User & { garage_name: string | null; extra_garage_ids: number[] }

const TYPES: VehicleType[] = ['VN', 'VO', 'VR', 'VD']
const data = ref<GroupData | null>(null)
const members = ref<Member[] | null>(null)
const error = ref('')
const busy = ref(false)

async function load() {
  error.value = ''
  try {
    data.value = await get<GroupData>('/group')
    members.value = (await get<{ data: Member[] }>('/group/users')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

async function saveDefaults(change: Partial<ModuleSettings>) {
  if (!data.value) return
  if (change.vehicle_types && !change.vehicle_types.length) return toast('Gardez au moins un type de véhicule.', 'error')
  busy.value = true
  try {
    data.value = await patch<GroupData>('/group', change)
    await loadContext()
    toast('Réglage du groupe enregistré.')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

/** null : le garage reprend la valeur du groupe. */
async function saveGarage(garageId: number, change: Record<string, unknown>) {
  if (Array.isArray(change.vehicle_types) && !change.vehicle_types.length) return toast('Gardez au moins un type de véhicule.', 'error')
  busy.value = true
  try {
    data.value = await patch<GroupData>(`/group/garages/${garageId}`, change)
    await loadContext()
    toast('Réglage du garage enregistré.')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

function boolChoice(v: { value: boolean; source: Source }): string {
  return v.source === 'garage' ? (v.value ? 'on' : 'off') : 'inherit'
}
function onBool(garageId: number, key: 'inventory_simple' | 'inventory_full', choice: string) {
  saveGarage(garageId, { [key]: choice === 'inherit' ? null : choice === 'on' })
}
function toggleType(garageId: number, current: VehicleType[], t: VehicleType) {
  const next = current.includes(t) ? current.filter((x) => x !== t) : [...current, t]
  saveGarage(garageId, { vehicle_types: TYPES.filter((x) => next.includes(x)) })
}
function toggleDefaultType(t: VehicleType) {
  if (!data.value) return
  const cur = data.value.defaults.vehicle_types
  const next = cur.includes(t) ? cur.filter((x) => x !== t) : [...cur, t]
  saveDefaults({ vehicle_types: TYPES.filter((x) => next.includes(x)) })
}

// ---------- accès aux garages ----------
const garageList = computed(() => data.value?.garages ?? [])
async function toggleAccess(m: Member, garageId: number) {
  const next = m.extra_garage_ids.includes(garageId) ? m.extra_garage_ids.filter((x) => x !== garageId) : [...m.extra_garage_ids, garageId]
  try {
    const r = await put<Member>(`/group/users/${m.id}/garages`, { garage_ids: next })
    m.extra_garage_ids = r.extra_garage_ids
    toast(`Accès de ${m.name} enregistré.`)
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
const hasPerm = (m: Member, p: Perm) => (m.granted ?? []).includes(p)
</script>

<template>
  <h1>{{ data?.group.name ?? 'Groupe' }}</h1>
  <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>

  <template v-if="data">
    <section class="card" aria-labelledby="def-t">
      <h2 id="def-t">Réglages par défaut</h2>
      <p class="muted small" style="margin: 0">S'appliquent à tous les garages du groupe, sauf réglage propre à un garage (plus bas).</p>
      <label class="chk"><input type="checkbox" :checked="data.defaults.inventory_simple" :disabled="busy" @change="saveDefaults({ inventory_simple: ($event.target as HTMLInputElement).checked })" /> Inventaire simple (tour du parc)</label>
      <label class="chk"><input type="checkbox" :checked="data.defaults.inventory_full" :disabled="busy" @change="saveDefaults({ inventory_full: ($event.target as HTMLInputElement).checked })" /> Inventaire complet (stock du DMS, équipes, validation)</label>
      <div class="row" style="gap: 14px">
        <span class="small muted">Types de véhicules :</span>
        <label v-for="t in TYPES" :key="t" class="chk" :title="TYPE_LABEL[t]">
          <input type="checkbox" :checked="data.defaults.vehicle_types.includes(t)" :disabled="busy" @change="toggleDefaultType(t)" /> {{ t }}
        </label>
      </div>
    </section>

    <section class="col" style="gap: 10px" aria-labelledby="gar-t">
      <h2 id="gar-t">Garage par garage</h2>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th>Garage</th><th>Inventaire simple</th><th>Inventaire complet</th><th>Types de véhicules</th></tr></thead>
          <tbody>
            <tr v-for="g in data.garages" :key="g.id">
              <td style="font-weight: 500">{{ g.name }}</td>
              <td v-for="k in ['inventory_simple', 'inventory_full'] as const" :key="k">
                <select class="f f-sm" :value="boolChoice(g.settings[k])" :disabled="busy" @change="onBool(g.id, k, ($event.target as HTMLSelectElement).value)">
                  <option value="inherit">Comme le groupe ({{ data.defaults[k] ? 'oui' : 'non' }})</option>
                  <option value="on">Oui</option>
                  <option value="off">Non</option>
                </select>
              </td>
              <td>
                <div class="row" style="gap: 10px">
                  <label v-for="t in TYPES" :key="t" class="chk" :title="TYPE_LABEL[t]">
                    <input type="checkbox" :checked="g.settings.vehicle_types.value.includes(t)" :disabled="busy" @change="toggleType(g.id, g.settings.vehicle_types.value, t)" /> {{ t }}
                  </label>
                  <span v-if="g.settings.vehicle_types.source === 'garage'" class="small">
                    · <button type="button" class="btn-link" :disabled="busy" @click="saveGarage(g.id, { vehicle_types: null })">Comme le groupe</button>
                  </span>
                  <span v-else class="small muted">(groupe)</span>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="col" style="gap: 10px" aria-labelledby="acc-t">
      <h2 id="acc-t">Accès aux autres garages</h2>
      <p class="muted small" style="margin: 0">Une personne voit son garage. Cochez les autres garages où elle peut travailler (renfort d'inventaire, responsable de plusieurs sites). Ses droits se règlent dans Réglages, Équipe.</p>
      <div class="table-wrap">
        <table class="t">
          <thead>
            <tr><th>Personne</th><th>Rôle</th><th>Garage</th><th v-for="g in garageList" :key="g.id">{{ g.name }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="m in members ?? []" :key="m.id">
              <td>
                <span style="font-weight: 500">{{ m.name }}</span>
                <span v-if="hasPerm(m, 'inventory.full.manage')" class="small muted"> · responsable inventaire</span>
              </td>
              <td class="soft">{{ m.role_label }}</td>
              <td class="soft">{{ m.garage_name ?? 'Tout le groupe' }}</td>
              <td v-for="g in garageList" :key="g.id">
                <span v-if="m.role === 'group_admin' || m.garage_id === g.id" class="muted small">Oui</span>
                <input v-else type="checkbox" :checked="m.extra_garage_ids.includes(g.id)" :aria-label="`${m.name} à ${g.name}`" @change="toggleAccess(m, g.id)" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </template>
</template>
