<script setup lang="ts">
// Inventaires du parc faits avec l'appli : la liste, du plus récent au plus ancien.
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { del, get, patch, post, errorMessage } from '../api'
import { isManager, toast } from '../session'
import type { InventoryLocation, InventorySummary } from '../types'

const router = useRouter()
const list = ref<InventorySummary[] | null>(null)
const error = ref('')

async function load() {
  error.value = ''
  try {
    list.value = (await get<{ data: InventorySummary[] }>('/inventories')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

// Lieux d'inventaire : l'appli demande dans lequel on se trouve avant de commencer un tour.
const places = ref<InventoryLocation[]>([])
const newPlace = ref('')
const placeBusy = ref(false)
async function loadPlaces() {
  try {
    places.value = (await get<{ data: InventoryLocation[] }>('/inventory-locations')).data
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
onMounted(loadPlaces)
async function addPlace() {
  const name = newPlace.value.trim()
  if (!name) return
  placeBusy.value = true
  try {
    places.value.push(await post<InventoryLocation>('/inventory-locations', { name }))
    newPlace.value = ''
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    placeBusy.value = false
  }
}
async function renamePlace(p: InventoryLocation) {
  const name = window.prompt('Nouveau nom du lieu', p.name)?.trim()
  if (!name || name === p.name) return
  try {
    Object.assign(p, await patch<InventoryLocation>(`/inventory-locations/${p.id}`, { name }))
    load()
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function removePlace(p: InventoryLocation) {
  if (!window.confirm(`Supprimer le lieu « ${p.name} » ? Les inventaires déjà faits dans ce lieu sont conservés.`)) return
  try {
    await del(`/inventory-locations/${p.id}`)
    places.value = places.value.filter((x) => x.id !== p.id)
    load()
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}

const day = (iso: string | null) => {
  if (!iso) return '–'
  const s = new Date(iso).toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })
  return s.charAt(0).toUpperCase() + s.slice(1)
}
const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '')
</script>

<template>
  <div class="page">
    <div class="page-head">
      <div class="col" style="gap: 2px">
        <h1>Inventaires du parc</h1>
        <span class="muted" style="font-size: 13px">Faits avec l'appli mobile : vous faites le tour du parking, l'appli lit les plaques et les compare aux voitures de votre parc.</span>
      </div>
    </div>

    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>

    <section v-if="isManager || places.length" class="places" aria-labelledby="pl-t">
      <div class="col" style="gap: 2px">
        <h2 id="pl-t" class="h2">Lieux</h2>
        <span class="muted" style="font-size: 13px">Si vos voitures sont réparties entre plusieurs endroits (parc, atelier, second parking), créez un lieu pour chacun. L'appli demande le lieu avant chaque tour, et une voiture lue dans deux lieux est placée là où elle a été lue en dernier.</span>
      </div>
      <ul v-if="places.length" class="chips">
        <li v-for="p in places" :key="p.id" class="chip">
          <span>{{ p.name }}</span>
          <template v-if="isManager">
            <button type="button" class="btn-link" @click="renamePlace(p)">Renommer</button>
            <button type="button" class="btn-link danger" @click="removePlace(p)">Supprimer</button>
          </template>
        </li>
      </ul>
      <form v-if="isManager" class="row" style="gap: 8px" @submit.prevent="addPlace">
        <input v-model="newPlace" class="f f-sm" style="max-width: 240px" maxlength="60" placeholder="Nom du lieu, par exemple Atelier" aria-label="Nom du nouveau lieu" />
        <button type="submit" class="btn btn-sm" :disabled="placeBusy || !newPlace.trim()">Ajouter le lieu</button>
      </form>
    </section>

    <div class="table-wrap">
      <table class="t">
        <thead>
          <tr><th>Date</th><th>Lieu</th><th>Fait par</th><th class="r">Retrouvées</th><th class="r">Non vues</th><th class="r hide-s">Dans un autre lieu</th><th class="r">Hors parc</th><th class="r hide-s">Images</th></tr>
        </thead>
        <tbody>
          <template v-if="!list && !error">
            <tr v-for="i in 3" :key="i"><td colspan="8"><span class="skel" style="display: block; width: 260px; height: 14px" /></td></tr>
          </template>
          <tr v-for="inv in list ?? []" :key="inv.id" class="clickable" @click="router.push(`/vehicles/inventaires/${inv.id}`)">
            <td>
              <RouterLink :to="`/vehicles/inventaires/${inv.id}`" class="day" @click.stop>{{ day(inv.created_at) }}</RouterLink>
              <span class="muted" style="font-size: 12px; margin-left: 6px">{{ time(inv.created_at) }}</span>
              <span v-if="inv.status === 'running'" class="pill" style="margin-left: 6px; background: #e0f0ff; color: #00428a">En cours</span>
            </td>
            <td class="soft">{{ inv.location?.name ?? '–' }}</td>
            <td class="soft">{{ inv.user ?? '–' }}</td>
            <td class="r">{{ inv.found }}</td>
            <td class="r" :style="{ color: inv.missing ? 'var(--amber-ink)' : undefined, fontWeight: inv.missing ? 600 : undefined }">{{ inv.missing }}</td>
            <td class="r soft hide-s">{{ inv.elsewhere }}</td>
            <td class="r">{{ inv.unknown }}</td>
            <td class="r soft hide-s">{{ inv.frames }}</td>
          </tr>
        </tbody>
      </table>
      <div v-if="list && !list.length" class="empty">
        <strong>Aucun inventaire pour l'instant</strong>
        <span>Dans l'appli mobile, touchez « Faire l'inventaire du parc » et faites le tour du parking.</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.page {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.places {
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 1px 0 rgba(0, 0, 0, 0.07), 0 0 0 1px rgba(0, 0, 0, 0.05);
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.chips {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.chip {
  display: flex;
  align-items: center;
  gap: 10px;
  background: #f4f4f4;
  border-radius: 8px;
  padding: 5px 10px;
  font-size: 14px;
  font-weight: 550;
}
.chip .btn-link {
  font-weight: 400;
  font-size: 13px;
}
.danger {
  color: var(--red-ink);
}
.day {
  color: var(--ink);
  font-weight: 550;
  text-decoration: none;
}
.day:hover {
  text-decoration: underline;
  color: var(--ink);
}
</style>
