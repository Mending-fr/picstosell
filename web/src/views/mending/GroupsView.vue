<script setup lang="ts">
// Espace Mending : groupes de garages. Mending crée le groupe, y range les garages et règle les activités par défaut.
// L'administrateur du groupe ajuste ensuite garage par garage (page Groupe côté garage).
import { onMounted, reactive, ref } from 'vue'
import { ApiError, del, get, patch, post, errorMessage } from '../../api'
import { session, toast } from '../../session'
import { TYPE_LABEL } from '../../team'
import AppModal from '../../components/AppModal.vue'
import MoreMenu, { type MenuItem } from '../../components/MoreMenu.vue'
import type { ModuleSettings, VehicleType } from '../../types'

interface Group {
  id: number
  name: string
  settings: ModuleSettings
  garages: { id: number; name: string; slug: string }[]
}

const TYPES: VehicleType[] = ['VN', 'VO', 'VR', 'VD']
const groups = ref<Group[] | null>(null)
const error = ref('')

async function load() {
  error.value = ''
  try {
    groups.value = (await get<{ data: Group[] }>('/admin/groups')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

// ---------- créer ou modifier ----------
const editing = ref<Group | 'new' | null>(null)
const form = reactive({ name: '', garage_ids: [] as number[], inventory_simple: true, inventory_full: false, vehicle_types: ['VO'] as VehicleType[] })
const errors = ref<Record<string, string>>({})
const saving = ref(false)

function open(g: Group | 'new') {
  editing.value = g
  errors.value = {}
  if (g === 'new') Object.assign(form, { name: '', garage_ids: [], inventory_simple: true, inventory_full: false, vehicle_types: ['VO'] })
  else Object.assign(form, { name: g.name, garage_ids: g.garages.map((x) => x.id), ...g.settings, vehicle_types: [...g.settings.vehicle_types] })
}

/** Un garage ne fait partie que d'un groupe : on signale s'il est déjà ailleurs. */
function otherGroup(garageId: number): string | null {
  const g = (groups.value ?? []).find((x) => x.garages.some((y) => y.id === garageId) && (editing.value === 'new' || x.id !== editing.value?.id))
  return g ? g.name : null
}

async function save() {
  errors.value = {}
  if (!form.name.trim()) errors.value.name = 'Donnez un nom au groupe.'
  if (!form.vehicle_types.length) errors.value.vehicle_types = 'Activez au moins un type de véhicule.'
  if (Object.keys(errors.value).length) return
  saving.value = true
  const body = { ...form, name: form.name.trim() }
  try {
    if (editing.value === 'new') await post('/admin/groups', body)
    else if (editing.value) await patch(`/admin/groups/${editing.value.id}`, body)
    toast('Groupe enregistré.')
    editing.value = null
    load()
  } catch (e) {
    if (e instanceof ApiError && e.status === 422 && Object.keys(e.errors).length) for (const [k, m] of Object.entries(e.errors)) errors.value[k] = m[0]
    else toast(errorMessage(e), 'error')
  } finally {
    saving.value = false
  }
}

async function remove(g: Group) {
  if (!window.confirm(`Supprimer le groupe ${g.name} ? Ses garages restent, sans groupe, avec les réglages par défaut de la plateforme.`)) return
  try {
    await del(`/admin/groups/${g.id}`)
    toast('Groupe supprimé.')
    load()
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}

function menu(g: Group): MenuItem[] {
  return [
    { label: 'Modifier', action: () => open(g) },
    { label: 'Supprimer', action: () => remove(g), danger: true },
  ]
}
</script>

<template>
  <div class="page">
    <div class="page-head">
      <h1>Groupes</h1>
      <button type="button" class="btn btn-primary" @click="open('new')">Créer un groupe</button>
    </div>
    <p class="muted" style="margin-top: 0">
      Un groupe réunit plusieurs garages (sociétés, sites). Ses réglages s'appliquent par défaut à tous ses garages ; l'administrateur du groupe les ajuste ensuite garage par garage.
    </p>
    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>

    <div class="table-wrap">
      <table class="t">
        <thead>
          <tr><th>Groupe</th><th>Garages</th><th>Activités par défaut</th><th>Types</th><th><span class="sr-only">Actions</span></th></tr>
        </thead>
        <tbody>
          <tr v-if="!groups && !error"><td colspan="5"><span class="skel" style="display: block; width: 240px; height: 14px" /></td></tr>
          <tr v-for="g in groups ?? []" :key="g.id">
            <td style="font-weight: 500">{{ g.name }}</td>
            <td class="soft">{{ g.garages.map((x) => x.name).join(', ') || 'Aucun garage' }}</td>
            <td class="soft">
              {{ [g.settings.inventory_simple ? 'Inventaire simple' : null, g.settings.inventory_full ? 'Inventaire complet' : null].filter(Boolean).join(', ') || 'Aucune' }}
            </td>
            <td><span v-for="t in g.settings.vehicle_types" :key="t" class="vt" style="margin-right: 4px">{{ t }}</span></td>
            <td style="text-align: right"><MoreMenu :items="menu(g)" label="Gérer" /></td>
          </tr>
          <tr v-if="groups && !groups.length"><td colspan="5" class="muted">Aucun groupe pour l'instant.</td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <AppModal v-if="editing" :title="editing === 'new' ? 'Créer un groupe' : `Groupe ${editing.name}`" @close="editing = null">
    <form id="grp" class="col" style="gap: 14px" @submit.prevent="save">
      <label class="lbl">
        Nom du groupe
        <input v-model="form.name" class="f" :aria-invalid="!!errors.name" />
        <span v-if="errors.name" class="err">{{ errors.name }}</span>
      </label>
      <fieldset class="box">
        <legend>Garages du groupe</legend>
        <label v-for="g in session.garages" :key="g.id" class="chk">
          <input v-model="form.garage_ids" type="checkbox" :value="g.id" />
          {{ g.name }}
          <span v-if="otherGroup(g.id)" class="small muted">(aujourd'hui dans {{ otherGroup(g.id) }})</span>
        </label>
      </fieldset>
      <fieldset class="box">
        <legend>Activités ouvertes par défaut</legend>
        <label class="chk"><input v-model="form.inventory_simple" type="checkbox" /> Inventaire simple (tour du parc)</label>
        <label class="chk"><input v-model="form.inventory_full" type="checkbox" /> Inventaire complet (stock du DMS, équipes, validation)</label>
      </fieldset>
      <fieldset class="box">
        <legend>Types de véhicules gérés</legend>
        <label v-for="t in TYPES" :key="t" class="chk"><input v-model="form.vehicle_types" type="checkbox" :value="t" /> {{ TYPE_LABEL[t] }}</label>
        <span v-if="errors.vehicle_types" class="err">{{ errors.vehicle_types }}</span>
      </fieldset>
    </form>
    <template #footer>
      <button type="button" class="btn" @click="editing = null">Annuler</button>
      <button type="submit" form="grp" class="btn btn-primary" :disabled="saving"><span v-if="saving" class="spinner" aria-hidden="true" />Enregistrer</button>
    </template>
  </AppModal>
</template>

<style scoped>
.box {
  border: 1px solid #e3e3e3;
  border-radius: 10px;
  padding: 10px 14px 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
}
.box legend {
  font-weight: 600;
  font-size: 13px;
  padding: 0 4px;
}
</style>
