<script setup lang="ts">
// Lieux d'inventaire (parc, atelier, local de stockage…) et leurs zones.
// Un lieu appartient au garage, ou à tout le groupe (droit « paramètres du groupe »).
// Un lieu, ou une zone, peut n'accepter que certains types : un VO lu dans une zone VN devient une anomalie « hors zone ».
// Une zone sans type reprend ceux de son lieu ; ses types restent compris dans ceux du lieu.
import { computed, onMounted, ref } from 'vue'
import { del, get, patch, post, errorMessage } from '../api'
import { can, session, toast } from '../session'
import { askConfirm } from '../confirm'
import { TYPE_LABEL } from '../team'
import type { InventoryLocation, InventoryZone, VehicleType } from '../types'

const places = ref<InventoryLocation[] | null>(null)
const error = ref('')
const newName = ref('')
const newScope = ref<'garage' | 'group'>('garage')
const busy = ref(false)
const types = computed<VehicleType[]>(() => (session.context?.types ?? []).map((t) => t.key))
const canGroup = computed(() => can('settings.group') && !!session.context?.garage.group_id)

async function load() {
  error.value = ''
  try {
    places.value = (await get<{ data: InventoryLocation[] }>('/inventory-locations')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

const editable = (p: InventoryLocation) => (p.scope === 'group' ? canGroup.value : can('settings.locations'))

async function addPlace() {
  const name = newName.value.trim()
  if (!name) return
  busy.value = true
  try {
    const p = await post<InventoryLocation>('/inventory-locations', { name, scope: newScope.value })
    places.value = [...(places.value ?? []), p]
    newName.value = ''
    toast('Lieu créé.')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}
async function renamePlace(p: InventoryLocation) {
  const name = window.prompt('Nouveau nom du lieu', p.name)?.trim()
  if (!name || name === p.name) return
  try {
    Object.assign(p, await patch<InventoryLocation>(`/inventory-locations/${p.id}`, { name }))
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function removePlace(p: InventoryLocation) {
  if (!(await askConfirm({ title: 'Supprimer ce lieu ?', subjects: [p.name], message: 'Ses zones sont supprimées avec lui. Les inventaires déjà faits sont conservés.', confirm: 'Supprimer le lieu', danger: true }))) return
  try {
    await del(`/inventory-locations/${p.id}`)
    places.value = (places.value ?? []).filter((x) => x.id !== p.id)
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}

// ---------- zones ----------
const zoneName = ref<Record<number, string>>({})
async function addZone(p: InventoryLocation) {
  const name = (zoneName.value[p.id] ?? '').trim()
  if (!name) return
  try {
    const z = await post<InventoryZone>(`/inventory-locations/${p.id}/zones`, { name })
    p.zones = [...(p.zones ?? []), z]
    zoneName.value[p.id] = ''
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function renameZone(p: InventoryLocation, z: InventoryZone) {
  const name = window.prompt('Nouveau nom de la zone', z.name)?.trim()
  if (!name || name === z.name) return
  try {
    Object.assign(z, await patch<InventoryZone>(`/inventory-locations/${p.id}/zones/${z.id}`, { name }))
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function toggleZoneType(p: InventoryLocation, z: InventoryZone, t: VehicleType) {
  const next = z.vehicle_types.includes(t) ? z.vehicle_types.filter((x) => x !== t) : [...z.vehicle_types, t]
  try {
    Object.assign(z, await patch<InventoryZone>(`/inventory-locations/${p.id}/zones/${z.id}`, { name: z.name, vehicle_types: next }))
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function togglePlaceType(p: InventoryLocation, t: VehicleType) {
  const cur = p.vehicle_types ?? []
  const next = cur.includes(t) ? cur.filter((x) => x !== t) : [...cur, t]
  try {
    Object.assign(p, await patch<InventoryLocation>(`/inventory-locations/${p.id}`, { name: p.name, vehicle_types: next }))
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
/** Types proposés pour les zones d'un lieu : ceux du lieu s'il en a, sinon tous. */
function zoneChoices(p: InventoryLocation): VehicleType[] {
  return p.vehicle_types?.length ? types.value.filter((t) => p.vehicle_types!.includes(t)) : types.value
}
function zoneHint(p: InventoryLocation, z: InventoryZone): string {
  if (z.vehicle_types.length) return 'seulement'
  return p.vehicle_types?.length ? `comme le lieu (${p.vehicle_types.join(', ')})` : 'tous les types'
}
async function removeZone(p: InventoryLocation, z: InventoryZone) {
  if (!(await askConfirm({ title: 'Supprimer cette zone ?', subjects: [`${p.name} · ${z.name}`], message: 'Les inventaires déjà faits sont conservés.', confirm: 'Supprimer la zone', danger: true }))) return
  try {
    await del(`/inventory-locations/${p.id}/zones/${z.id}`)
    p.zones = (p.zones ?? []).filter((x) => x.id !== z.id)
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
</script>

<template>
  <div class="col" style="gap: 14px">
    <p class="muted" style="margin: 0">
      Les lieux et les zones servent à répartir le comptage entre les équipes. Un lieu ou une zone réservé à certains types (par exemple « VO seulement ») signale les véhicules mal rangés. Une zone sans type reprend ceux de son lieu.
    </p>
    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>
    <p v-else-if="!places" class="muted">Chargement…</p>

    <section v-for="p in places ?? []" :key="p.id" class="card place">
      <div class="row between">
        <h3 style="margin: 0">{{ p.name }} <span v-if="p.scope === 'group'" class="tag">Tout le groupe</span></h3>
        <span v-if="editable(p)" class="row" style="gap: 12px">
          <button type="button" class="btn-link" @click="renamePlace(p)">Renommer</button>
          <button type="button" class="btn-link danger" @click="removePlace(p)">Supprimer</button>
        </span>
      </div>
      <div class="row ptypes">
        <span class="small" style="font-weight: 500">Types acceptés</span>
        <label v-for="t in types" :key="t" class="chk" :title="TYPE_LABEL[t]">
          <input type="checkbox" :checked="(p.vehicle_types ?? []).includes(t)" :disabled="!editable(p)" @change="togglePlaceType(p, t)" /> {{ t }}
        </label>
        <span class="small muted">{{ p.vehicle_types?.length ? 'seulement, repris par les zones sans type' : 'tous les types' }}</span>
      </div>
      <table v-if="p.zones?.length" class="zones">
        <tbody>
          <tr v-for="z in p.zones" :key="z.id">
            <td style="font-weight: 500">{{ z.name }}</td>
            <td>
              <span class="row" style="gap: 10px">
                <label v-for="t in zoneChoices(p)" :key="t" class="chk" :title="TYPE_LABEL[t]">
                  <input type="checkbox" :checked="z.vehicle_types.includes(t)" :disabled="!editable(p)" @change="toggleZoneType(p, z, t)" /> {{ t }}
                </label>
                <span class="small muted">{{ zoneHint(p, z) }}</span>
              </span>
            </td>
            <td style="text-align: right; white-space: nowrap">
              <template v-if="editable(p)">
                <button type="button" class="btn-link" @click="renameZone(p, z)">Renommer</button>
                <button type="button" class="btn-link danger" style="margin-left: 10px" @click="removeZone(p, z)">Supprimer</button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="small muted" style="margin: 0">Aucune zone : le lieu se compte d'un seul tenant.</p>
      <form v-if="editable(p)" class="row" style="gap: 8px" @submit.prevent="addZone(p)">
        <input v-model="zoneName[p.id]" class="f f-sm" style="max-width: 240px" maxlength="60" placeholder="Nouvelle zone, par exemple Rangée VN" :aria-label="`Nouvelle zone dans ${p.name}`" />
        <button type="submit" class="btn btn-sm" :disabled="!(zoneName[p.id] ?? '').trim()">Créer la zone</button>
      </form>
    </section>

    <form v-if="can('settings.locations') || canGroup" class="row" style="gap: 8px" @submit.prevent="addPlace">
      <input v-model="newName" class="f" style="max-width: 280px" maxlength="60" placeholder="Nouveau lieu, par exemple Atelier" aria-label="Nom du nouveau lieu" />
      <select v-if="canGroup" v-model="newScope" class="f" style="max-width: 200px" aria-label="Portée du lieu">
        <option value="garage">Ce garage</option>
        <option value="group">Tout le groupe</option>
      </select>
      <button type="submit" class="btn btn-primary" :disabled="busy || !newName.trim()">Créer le lieu</button>
    </form>
  </div>
</template>

<style scoped>
.place {
  gap: 10px;
}
.tag {
  font-size: 12px;
  font-weight: 500;
  background: #eef3f6;
  border-radius: 6px;
  padding: 2px 6px;
  margin-left: 6px;
}
.ptypes {
  gap: 10px;
  flex-wrap: wrap;
}
.zones {
  width: 100%;
  border-collapse: collapse;
}
.zones td {
  padding: 6px 0;
  border-top: 1px solid #f0f0f0;
}
</style>
