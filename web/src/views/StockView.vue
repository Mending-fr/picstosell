<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { get, post, errorMessage } from '../api'
import { STATUS, euros, num, days, vehicleTitle, fuelLabel } from '../labels'
import { isManager, session, toast } from '../session'
import { modals, openAdd } from '../modals'
import StatusPill from '../components/StatusPill.vue'
import type { Vehicle, VehicleStatus, VehicleType } from '../types'

const route = useRoute()
const router = useRouter()
const all = ref<Vehicle[] | null>(null)
const error = ref('')

/**
 * Deux usages de la même liste :
 * - « sale » (Vente, Annonces) : les voitures au showroom, par étape de mise en vente ;
 * - « stock » (Gestion de parc, Stock) : tout le parc, tous types, au showroom ou non.
 */
const mode = computed<'sale' | 'stock'>(() => (route.meta.mode === 'stock' ? 'stock' : 'sale'))
const base = computed(() => (all.value ?? []).filter((v) => mode.value === 'stock' || v.in_showroom))

type Tab = 'all' | 'stock' | 'showroom' | 'to_photograph' | 'to_review' | 'ready' | 'online' | 'sold'
interface TabDef {
  id: Tab
  label: string
  match: (v: Vehicle) => boolean
}
const has = (...st: VehicleStatus[]) => (v: Vehicle) => st.includes(v.status)
const SALE_TABS: TabDef[] = [
  { id: 'all', label: 'Toutes', match: has('to_photograph', 'processing', 'to_review', 'ready', 'online', 'sold') },
  { id: 'to_photograph', label: 'À photographier', match: has('to_photograph', 'processing') },
  { id: 'to_review', label: 'À vérifier', match: has('to_review') },
  { id: 'ready', label: 'Prêtes', match: has('ready') },
  { id: 'online', label: 'En ligne', match: has('online') },
  { id: 'sold', label: 'Vendues', match: has('sold') },
]
const STOCK_TABS: TabDef[] = [
  { id: 'all', label: 'Tout le parc', match: (v) => v.status !== 'sold' },
  { id: 'showroom', label: 'Au showroom', match: (v) => v.in_showroom && v.status !== 'sold' },
  // Véhicules du stock (import du DMS, inventaire) qui ne sont pas au showroom.
  { id: 'stock', label: 'Hors showroom', match: (v) => !v.in_showroom && v.status !== 'sold' },
  { id: 'sold', label: 'Vendus', match: has('sold') },
]
const TABS = computed(() => (mode.value === 'stock' ? STOCK_TABS : SALE_TABS))

const tab = ref<Tab>((TABS.value.find((t) => t.id === route.query.status)?.id ?? 'all') as Tab)
const q = ref(typeof route.query.q === 'string' ? route.query.q : '')
const type = ref<VehicleType | ''>(typeof route.query.type === 'string' ? (route.query.type as VehicleType) : '')
const types = computed(() => session.context?.types ?? [])

// Le menu (À vérifier, Vendues) change l'étape par l'adresse (?status=), sans recharger la page.
watch(
  () => [route.query.status, mode.value],
  ([v]) => {
    const t = TABS.value.find((x) => x.id === v)?.id ?? 'all'
    if (t !== tab.value) tab.value = t as Tab
  },
)

// La recherche de la barre du haut arrive par l'adresse (?q=), même quand on est déjà sur le stock.
watch(
  () => route.query.q,
  (v) => {
    const s = typeof v === 'string' ? v : ''
    if (s !== q.value.trim()) q.value = s
  },
)

watch([tab, q, type], () => {
  page.value = 1
  const query: Record<string, string> = {}
  if (tab.value !== 'all') query.status = tab.value
  if (q.value.trim()) query.q = q.value.trim()
  if (type.value) query.type = type.value
  router.replace({ query })
})

async function load() {
  error.value = ''
  try {
    all.value = (await get<{ data: Vehicle[] }>('/vehicles')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(() => {
  load()
  // Ancien lien /vehicles/new : on ouvre la modale d'ajout par-dessus le stock.
  if (route.query.ajouter) {
    const query = { ...route.query }
    delete query.ajouter
    router.replace({ query })
    openAdd('', mode.value === 'sale')
  }
})
watch(
  () => modals.version,
  () => load(),
)

function matchesQ(v: Vehicle, s: string) {
  if (!s) return true
  const plate = (v.plate ?? '').replace(/[^A-Z0-9]/gi, '').toLowerCase()
  const sq = s.replace(/[^a-z0-9]/gi, '').toLowerCase()
  const ids = `${v.vin ?? ''} ${v.dms_dossier ?? ''}`.toLowerCase()
  return `${v.plate ?? ''} ${v.make ?? ''} ${v.model ?? ''} ${v.version ?? ''}`.toLowerCase().includes(s) || (!!sq && (plate.includes(sq) || ids.includes(sq)))
}

const searched = computed(() => {
  const s = q.value.trim().toLowerCase()
  return base.value.filter((v) => matchesQ(v, s) && (!type.value || v.type === type.value))
})
const rows = computed(() => {
  const t = TABS.value.find((x) => x.id === tab.value) ?? TABS.value[0]
  return searched.value.filter(t.match)
})
const count = (t: TabDef) => searched.value.filter(t.match).length

// ---------- pages : autant de lignes que l'écran en affiche, sans défiler ----------
const page = ref(1)
const perPage = ref(10)
function fit() {
  // barre (64) + marges (60) + titre (40) + en-tête du tableau (42) + pied (44) ; une ligne fait 57 px
  perPage.value = Math.max(6, Math.floor((window.innerHeight - 64 - 60 - 40 - 42 - 44 - 20) / 57))
}
onMounted(() => {
  fit()
  window.addEventListener('resize', fit)
})
onBeforeUnmount(() => window.removeEventListener('resize', fit))
const pages = computed(() => Math.max(1, Math.ceil(rows.value.length / perPage.value)))
const shown = computed(() => {
  const p = Math.min(page.value, pages.value)
  return rows.value.slice((p - 1) * perPage.value, p * perPage.value)
})
const year = (v: Vehicle) => (v.first_registration ? v.first_registration.slice(0, 4) : '–')

function cta(v: Vehicle): string {
  if (v.status === 'sold' && v.published_at && mode.value === 'sale') return "Retirer l'annonce"
  if (mode.value === 'stock') return 'Voir'
  if (!isManager.value) return v.status === 'to_photograph' ? 'Ajouter les photos' : 'Voir'
  return STATUS[v.status].cta
}

const busy = ref<number | null>(null)
async function action(v: Vehicle) {
  if (v.status === 'sold' && v.published_at && mode.value === 'sale') {
    busy.value = v.id
    try {
      await post(`/vehicles/${v.id}/publish`, { published: false })
      v.published_at = null
      toast("L'annonce est retirée de votre site.")
    } catch (e) {
      toast(errorMessage(e), 'error')
    } finally {
      busy.value = null
    }
    return
  }
  router.push(`/vehicles/${v.id}`)
}

function exportCsv() {
  const head = ['Type', 'Plaque', 'VIN', 'Dossier', 'Marque', 'Modèle', 'Version', 'Prix', 'Kilométrage', 'Jours au parc', 'Au showroom', 'Demandes', 'Étape']
  const lines = rows.value.map((v) =>
    [v.type, v.plate, v.vin, v.dms_dossier, v.make, v.model, v.version, v.price, v.mileage, v.days_in_stock, v.in_showroom ? 'oui' : 'non', v.leads_count, STATUS[v.status].label]
      .map((x) => `"${String(x ?? '').replace(/"/g, '""')}"`)
      .join(';'),
  )
  const blob = new Blob(['﻿' + [head.join(';'), ...lines].join('\n')], { type: 'text/csv;charset=utf-8' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = `${mode.value === 'stock' ? 'parc' : 'annonces'}-${new Date().toISOString().slice(0, 10)}.csv`
  a.click()
  setTimeout(() => URL.revokeObjectURL(a.href), 2000)
}
</script>

<template>
  <div class="page-head">
    <div>
      <h1>{{ mode === 'stock' ? 'Stock' : 'Annonces' }}</h1>
      <p class="sub">{{ mode === 'stock' ? 'Tout le parc : VN, VO, VR, VD, au showroom ou non.' : 'Les voitures au showroom, de la prise de vue à la vente.' }}</p>
    </div>
    <div class="row">
      <button v-if="isManager" type="button" class="btn" :disabled="!rows.length" @click="exportCsv">Exporter la liste</button>
      <button type="button" class="btn btn-primary" aria-keyshortcuts="N" @click="openAdd('', mode === 'sale')">
        Ajouter une voiture<span class="kbd-inv" aria-hidden="true">N</span>
      </button>
    </div>
  </div>

  <p v-if="error" class="alert alert-error" role="alert">
    {{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button>
  </p>

  <div class="table-wrap">
    <div role="tablist" :aria-label="mode === 'stock' ? 'Filtrer le parc' : 'Filtrer par étape'" class="tabs tbar">
      <button v-for="t in TABS" :key="t.id" type="button" role="tab" class="tab" :aria-selected="tab === t.id" @click="tab = t.id">
        {{ t.label }}<span class="n">{{ all ? count(t) : '' }}</span>
      </button>
      <label v-if="types.length > 1" class="tsel">
        <span class="sr-only">Type de véhicule</span>
        <select v-model="type">
          <option value="">Tous les types</option>
          <option v-for="t in types" :key="t.key" :value="t.key">{{ t.key }} · {{ t.label }}</option>
        </select>
      </label>
      <span v-if="q.trim()" class="qchip">
        « {{ q.trim() }} »
        <button type="button" aria-label="Effacer la recherche" @click="q = ''">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </span>
    </div>
    <table class="t">
      <thead>
        <tr>
          <th>Voiture</th>
          <th>Type</th>
          <th>Plaque</th>
          <th>Année</th>
          <th class="c-fuel">Énergie</th>
          <th class="r">Km</th>
          <th class="r">Prix</th>
          <th>Au parc depuis</th>
          <th v-if="mode === 'sale'">Demandes</th>
          <th v-else>Dossier</th>
          <th>{{ mode === 'stock' ? 'Showroom' : 'Étape' }}</th>
          <th><span class="sr-only">Action</span></th>
        </tr>
      </thead>
      <tbody v-if="!all && !error">
        <tr v-for="i in 6" :key="i">
          <td><div class="row"><span class="skel thumb" /><span class="skel" style="width: 140px; height: 16px" /></div></td>
          <td v-for="j in 10" :key="j"><span class="skel" style="display: block; width: 70px; height: 16px" /></td>
        </tr>
      </tbody>
      <tbody v-else>
        <tr v-for="v in shown" :key="v.id" class="clickable" @click="router.push(`/vehicles/${v.id}`)">
          <td>
            <div class="row" style="flex-wrap: nowrap; gap: 12px">
              <img v-if="v.cover_url" :src="v.cover_url" alt="" class="thumb" loading="lazy" />
              <span v-else class="thumb ph" />
              <span class="col" style="gap: 1px; min-width: 0">
                <RouterLink :to="`/vehicles/${v.id}`" class="car-link" @click.stop>{{ vehicleTitle(v, false) }}</RouterLink>
                <span v-if="v.version" class="ver">{{ v.version }}</span>
              </span>
            </div>
          </td>
          <td><span class="vtype">{{ v.type }}</span></td>
          <td>
            <span v-if="v.plate" class="plate">{{ v.plate }}</span>
            <span v-else class="small muted" :title="v.vin ?? undefined">VIN …{{ (v.vin ?? '').slice(-6) }}</span>
          </td>
          <td>{{ year(v) }}</td>
          <td class="soft c-fuel">{{ fuelLabel(v.fuel) || '–' }}</td>
          <td class="r">{{ num(v.mileage) || '–' }}</td>
          <td class="r" style="font-weight: 500">{{ euros(v.price) || '–' }}</td>
          <td :style="{ color: v.days_in_stock > 45 ? 'var(--amber-ink)' : undefined, fontWeight: v.days_in_stock > 45 ? 500 : undefined }">{{ days(v.days_in_stock) }}</td>
          <td v-if="mode === 'sale'">{{ v.status === 'online' || v.status === 'sold' || v.leads_count ? v.leads_count : '–' }}</td>
          <td v-else class="soft">{{ v.dms_dossier ?? '–' }}</td>
          <td><StatusPill :status="v.status" /></td>
          <td style="text-align: right">
            <button type="button" class="btn-link" :disabled="busy === v.id" @click.stop="action(v)">{{ cta(v) }}</button>
          </td>
        </tr>
      </tbody>
    </table>
    <div v-if="all && !rows.length" class="empty">
      <template v-if="q.trim()">
        <strong>Aucune voiture ne correspond à « {{ q.trim() }} »</strong>
        <button type="button" class="btn" @click="q = ''">Effacer la recherche</button>
      </template>
      <template v-else-if="all.length === 0">
        <strong>{{ mode === 'stock' ? 'Votre parc est vide' : 'Aucune voiture au showroom' }}</strong>
        <span>{{ mode === 'stock' ? 'Ajoutez une voiture ou importez le stock du DMS depuis un inventaire complet.' : 'Ajoutez une voiture au showroom avec sa plaque.' }}</span>
        <button type="button" class="btn btn-primary" @click="openAdd('', mode === 'sale')">Ajouter une voiture</button>
      </template>
      <template v-else>Aucune voiture ici pour l'instant.</template>
    </div>
  </div>
  <div v-if="all && rows.length" class="foot">
    <span>
      {{ shown.length }} {{ shown.length > 1 ? 'voitures' : 'voiture' }} sur {{ rows.length }}
      <span class="sep">·</span> en orange : au parc depuis plus de 45 jours, le prix est peut-être à revoir
    </span>
    <span v-if="pages > 1" class="pager">
      <button type="button" class="btn-link" :disabled="page <= 1" @click="page--">‹ Précédentes</button>
      Page {{ Math.min(page, pages) }} sur {{ pages }}
      <button type="button" class="btn-link" :disabled="page >= pages" @click="page++">Suivantes ›</button>
    </span>
  </div>
</template>

<style scoped>
.sub {
  margin: 2px 0 0;
  font-size: 13px;
  color: var(--muted-3);
}
.tsel {
  margin-left: auto;
  align-self: center;
}
.tsel select {
  width: auto;
  max-width: 180px;
  height: 30px;
  font-size: 13px;
}
.vtype {
  display: inline-block;
  min-width: 30px;
  padding: 1px 6px;
  border-radius: 6px;
  background: #f1f1f1;
  font-size: 12px;
  font-weight: 650;
  text-align: center;
}
.tbar {
  padding: 8px;
  border-bottom: 1px solid #e3e3e3;
  align-items: center;
}
.qchip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 28px;
  padding: 0 4px 0 10px;
  border-radius: 8px;
  font-size: 12.5px;
  background: #1f2833;
  color: #fff;
  font-size: 13.5px;
}
.qchip button {
  width: 20px;
  height: 20px;
  border-radius: 6px;
  border: 0;
  background: rgba(255, 255, 255, 0.14);
  color: #fff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.t td {
  padding-top: 8px;
  padding-bottom: 8px;
  height: 40px;
}
.r {
  text-align: right;
}
/* Sur un écran moyen, l'énergie laisse la place à l'action de la ligne. */
@media (max-width: 1480px) {
  .c-fuel {
    display: none;
  }
}
.soft {
  color: var(--muted);
}
.ver {
  font-size: 12px;
  color: var(--muted-3);
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 280px;
}
.foot {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  font-size: 13px;
  color: var(--muted-3);
}
.sep {
  margin: 0 4px;
}
.pager {
  display: inline-flex;
  align-items: center;
  gap: 14px;
}
.pager .btn-link {
  font-size: 13px;
  min-height: 0;
}
.car-link {
  font-weight: 500;
  color: var(--ink);
  text-decoration: none;
}
.car-link:hover {
  text-decoration: underline;
  color: var(--ink);
}
</style>
