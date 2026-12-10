<script setup lang="ts">
// Un inventaire complet : préparation, comptage, validation des anomalies, journal.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { del, download, get, post, errorMessage } from '../api'
import { can, toast } from '../session'
import AppModal from '../components/AppModal.vue'
import ActivityLog from '../components/ActivityLog.vue'
import CampaignPrep from '../components/campaign/CampaignPrep.vue'
import CampaignProgress from '../components/campaign/CampaignProgress.vue'
import CampaignValidation from '../components/campaign/CampaignValidation.vue'
import CampaignRemarks from '../components/campaign/CampaignRemarks.vue'
import type { Campaign, CampaignStatus } from '../types'

const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id))
const c = ref<Campaign | null>(null)
const error = ref('')

const canManage = computed(() => can('inventory.full.manage'))
const canDeclare = computed(() => can('inventory.full.declare', 'inventory.full.manage'))

type Tab = 'prep' | 'count' | 'validation' | 'log'
const tab = ref<Tab>('prep')
const tabs = computed(() => {
  const t: { key: Tab; label: string }[] = [{ key: 'prep', label: 'Préparation' }]
  if (canManage.value && c.value && c.value.status !== 'draft') t.push({ key: 'count', label: 'Comptage' })
  if (c.value && (c.value.status === 'validating' || c.value.status === 'validated')) t.push({ key: 'validation', label: `Validation${c.value.unresolved_count ? ` (${c.value.unresolved_count})` : ''}` })
  if (canManage.value) t.push({ key: 'log', label: 'Journal' })
  return t
})
function defaultTab(s: CampaignStatus): Tab {
  if (s === 'counting') return canManage.value ? 'count' : 'prep'
  if (s === 'validating' || s === 'validated') return 'validation'
  return 'prep'
}

async function load(resetTab = false) {
  error.value = ''
  try {
    c.value = await get<Campaign>(`/campaigns/${id.value}`)
    const wanted = route.query.onglet as Tab | undefined
    if (resetTab) tab.value = wanted && tabs.value.some((t) => t.key === wanted) ? wanted : defaultTab(c.value.status)
    if (!tabs.value.some((t) => t.key === tab.value)) tab.value = defaultTab(c.value.status)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(() => load(true))
watch(id, () => load(true))
watch(tab, (t) => router.replace({ query: { ...route.query, onglet: t } }))

const PILL: Record<CampaignStatus, string> = { draft: 'grey', counting: 'blue', validating: 'amber', validated: 'green' }
const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }) : '')

// ---------- changements d'état ----------
const busy = ref(false)
async function action(path: 'start' | 'close' | 'reopen', confirmText: string, done: string) {
  if (!c.value || !window.confirm(confirmText)) return
  busy.value = true
  try {
    c.value = await post<Campaign>(`/campaigns/${c.value.id}/${path}`)
    tab.value = defaultTab(c.value.status)
    toast(done)
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}
const start = () =>
  action(
    'start',
    c.value?.expected_count
      ? `Ouvrir le comptage ? ${c.value.expected_count} véhicule(s) attendu(s). Les équipes pourront scanner depuis l'application.`
      : "Aucun fichier de stock importé : le stock attendu sera celui des véhicules connus dans PicsToSell pour les types activés. Ouvrir le comptage ?",
    'Comptage ouvert.',
  )
const close = () => action('close', 'Clôturer le comptage ? Les anomalies seront calculées. Les lectures tardives restent acceptées jusqu’à la validation.', 'Comptage clôturé : place à la validation.')
const reopen = () => action('reopen', 'Rouvrir le comptage ? Les équipes pourront à nouveau scanner. Les signalements déjà faits sont conservés.', 'Comptage rouvert.')

const validating = ref(false)
const vform = reactive({ with_reserves: false, reserves: '' })
function openValidate() {
  vform.with_reserves = !!c.value?.unresolved_count
  vform.reserves = ''
  validating.value = true
}
async function validate() {
  if (!c.value) return
  busy.value = true
  try {
    c.value = await post<Campaign>(`/campaigns/${c.value.id}/validate`, { with_reserves: vform.with_reserves, reserves: vform.reserves.trim() || null })
    validating.value = false
    toast('Inventaire validé. Le procès-verbal est disponible.')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

async function remove() {
  if (!c.value || !window.confirm(`Supprimer « ${c.value.name} » ? Cette action est définitive.`)) return
  try {
    await del(`/campaigns/${c.value.id}`)
    toast('Inventaire supprimé.')
    router.push('/inventaires')
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}

const slug = computed(() => (c.value?.name ?? 'inventaire').normalize('NFD').replace(/[^\w]+/g, '-').replace(/^-|-$/g, '').toLowerCase())
const exporting = ref(false)
async function exp(kind: 'export' | 'pv') {
  if (!c.value) return
  exporting.value = true
  try {
    await download(`/campaigns/${c.value.id}/${kind}`, kind === 'pv' ? `pv-${slug.value}.pdf` : `${slug.value}.xlsx`)
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <div class="page">
    <RouterLink to="/inventaires" class="small muted">← Inventaires complets</RouterLink>

    <p v-if="error" class="alert alert-error" role="alert" style="margin-top: 12px">{{ error }} <button type="button" class="btn-link" @click="load(true)">Réessayer</button></p>
    <div v-else-if="!c" style="margin-top: 16px"><span class="skel" style="display: block; width: 320px; height: 28px" /></div>

    <template v-else>
      <header class="row between" style="margin: 10px 0 6px; gap: 12px; align-items: flex-start">
        <div>
          <h1 style="margin: 0">{{ c.name }} <span class="cpill" :class="PILL[c.status]">{{ c.status_label }}</span></h1>
          <p class="muted small" style="margin: 6px 0 0">
            {{ c.garages.map((g) => g.name).join(' · ') }}
            <template v-if="c.scheduled_on"> · prévu le {{ new Date(c.scheduled_on).toLocaleDateString('fr-FR') }}</template>
            <template v-if="c.counting_started_at"> · comptage ouvert le {{ fmt(c.counting_started_at) }}</template>
            <template v-if="c.counting_closed_at"> · clôturé le {{ fmt(c.counting_closed_at) }}<template v-if="c.counting_closed_by"> par {{ c.counting_closed_by }}</template></template>
          </p>
        </div>
        <div class="row" style="gap: 8px; flex-wrap: wrap; justify-content: flex-end">
          <template v-if="canManage">
            <button v-if="c.status === 'draft'" type="button" class="btn btn-sm btn-danger" @click="remove">Supprimer</button>
            <button v-if="c.status === 'draft'" type="button" class="btn btn-primary" :disabled="busy" @click="start">Ouvrir le comptage</button>
            <button v-if="c.status === 'counting'" type="button" class="btn btn-primary" :disabled="busy" @click="close">Clôturer le comptage</button>
            <button v-if="c.status === 'validating'" type="button" class="btn" :disabled="busy" @click="reopen">Rouvrir le comptage</button>
            <button v-if="c.status === 'validating'" type="button" class="btn btn-primary" :disabled="busy" @click="openValidate">Valider l'inventaire</button>
          </template>
          <template v-if="c.status !== 'draft' && canDeclare">
            <button type="button" class="btn" :disabled="exporting" @click="exp('export')">Export Excel</button>
            <button v-if="c.status === 'validated'" type="button" class="btn" :disabled="exporting" @click="exp('pv')">Procès-verbal PDF</button>
          </template>
        </div>
      </header>

      <p v-if="c.status === 'validated'" class="alert" :class="c.with_reserves ? 'alert-warn' : 'alert-ok'" style="margin: 10px 0">
        Validé le {{ fmt(c.validated_at) }}<template v-if="c.validated_by"> par {{ c.validated_by }}</template>{{ c.with_reserves ? ', avec réserves' : '' }}.
        <template v-if="c.reserves"><br />{{ c.reserves }}</template>
      </p>

      <nav class="tabs" role="tablist" style="margin: 8px 0 12px">
        <button v-for="t in tabs" :key="t.key" type="button" role="tab" :aria-selected="tab === t.key" class="tab" :class="{ on: tab === t.key }" @click="tab = t.key">{{ t.label }}</button>
      </nav>

      <CampaignPrep v-if="tab === 'prep'" :campaign="c" :can-manage="canManage" @changed="load()" />
      <CampaignProgress v-else-if="tab === 'count'" :campaign="c" />
      <CampaignValidation v-else-if="tab === 'validation'" :key="c.status" :campaign="c" :can-declare="canDeclare" @changed="load()" />
      <CampaignRemarks v-if="(tab === 'count' || tab === 'validation') && c.remarks_count" :campaign="c" style="margin-top: 14px" />
      <section v-else-if="tab === 'log'" class="card"><ActivityLog subject-type="InventoryCampaign" :subject-id="c.id" /></section>
    </template>

    <AppModal v-if="validating && c" title="Valider l'inventaire" @close="validating = false">
      <div class="col" style="gap: 12px">
        <p style="margin: 0">
          {{ c.totals?.expected ?? c.expected_count }} attendus, {{ c.totals?.conform ?? 0 }} conformes, {{ c.anomalies_count }} anomalie(s)
          <template v-if="c.unresolved_count">, dont <strong>{{ c.unresolved_count }} non signalée(s)</strong></template>.
        </p>
        <p class="small muted" style="margin: 0">La validation verrouille l'inventaire : plus aucune lecture ni signalement. Les véhicules signalés « à ajouter au stock » sont créés.</p>
        <label class="chk"><input v-model="vform.with_reserves" type="checkbox" :disabled="!!c.unresolved_count" /> Valider avec réserves</label>
        <label v-if="vform.with_reserves" class="lbl">Réserves <textarea v-model="vform.reserves" class="f" rows="4" maxlength="5000" placeholder="Ex. 3 VO non retrouvés, recherche en cours avec le site de St Lo." /></label>
      </div>
      <template #footer>
        <button type="button" class="btn" @click="validating = false">Annuler</button>
        <button type="button" class="btn btn-primary" :disabled="busy || (vform.with_reserves && !vform.reserves.trim())" @click="validate">Valider</button>
      </template>
    </AppModal>
  </div>
</template>

<style scoped>
.tabs {
  display: flex;
  gap: 4px;
  border-bottom: 1px solid #e5e5e5;
}
.tab {
  border: 0;
  background: none;
  font: inherit;
  padding: 8px 12px;
  border-bottom: 2px solid transparent;
  cursor: pointer;
  color: #555;
}
.tab.on {
  color: #111;
  font-weight: 600;
  border-bottom-color: #111;
}
</style>
