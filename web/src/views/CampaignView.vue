<script setup lang="ts">
// Un inventaire complet : préparation, comptage, validation des anomalies, journal.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { del, download, get, post, errorMessage } from '../api'
import { askConfirm } from '../confirm'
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
const ORDER: CampaignStatus[] = ['draft', 'counting', 'validating', 'validated']
/** Les trois étapes, dans l'ordre : elles servent aussi d'onglets. */
const steps = computed(() => {
  const s = c.value?.status ?? 'draft'
  const at = ORDER.indexOf(s)
  const state = (current: number, done: number): 'done' | 'current' | 'todo' => (at >= done ? 'done' : at === current ? 'current' : 'todo')
  return [
    { key: 'prep' as Tab, n: 1, label: 'Préparation', hint: 'Stock attendu, zones et équipes', state: state(0, 1), open: true },
    { key: 'count' as Tab, n: 2, label: 'Comptage', hint: 'Les équipes comptent dans l\'application', state: state(1, 2), open: canManage.value && at >= 1 },
    { key: 'validation' as Tab, n: 3, label: 'Validation', hint: 'Anomalies signalées, puis procès-verbal', state: state(2, 3), open: at >= 2 },
  ]
})
const STATE_LABEL = { done: 'Terminée', current: 'En cours', todo: 'À venir' } as const
const allowed = (t: Tab) => (t === 'log' ? canManage.value : steps.value.some((x) => x.key === t && x.open))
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
    if (resetTab) tab.value = wanted && allowed(wanted) ? wanted : defaultTab(c.value.status)
    if (!allowed(tab.value)) tab.value = defaultTab(c.value.status)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(() => load(true))
watch(id, () => load(true))
watch(tab, (t) => router.replace({ query: { ...route.query, onglet: t } }))

const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }) : '')
const n = (count: number, one: string, many: string) => `${count} ${count > 1 ? many : one}`

// ---------- changements d'étape ----------
const busy = ref(false)
/** Zones sans équipe, remontées par l'onglet Préparation pour prévenir avant l'ouverture. */
const coverage = ref<{ total: number; uncovered: number } | null>(null)
async function move(path: 'start' | 'close' | 'reopen', done: string) {
  if (!c.value) return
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
async function start() {
  if (!c.value) return
  const points = [
    c.value.expected_count
      ? `${n(c.value.expected_count, 'véhicule attendu', 'véhicules attendus')}.`
      : 'Aucun fichier de stock importé : le stock attendu sera celui des véhicules déjà enregistrés dans PicsToSell.',
    `${n(c.value.teams.length, 'équipe', 'équipes')} ${c.value.teams.length > 1 ? 'pourront' : 'pourra'} compter depuis l'application.`,
  ]
  if (coverage.value?.uncovered) points.push(`${n(coverage.value.uncovered, 'zone', 'zones')} sur ${coverage.value.total} sans équipe. Vous pourrez encore les assigner pendant le comptage.`)
  points.push('Le stock attendu ne pourra plus être modifié.')
  if (await askConfirm({ title: 'Ouvrir le comptage ?', points, confirm: 'Ouvrir le comptage' })) await move('start', 'Comptage ouvert.')
}
async function close() {
  const ok = await askConfirm({
    title: 'Clôturer le comptage ?',
    points: ['Les anomalies sont relevées : véhicules manquants, hors stock, hors zone.', "Les comptages faits sans réseau avant la clôture sont encore acceptés jusqu'à la validation.", 'Vous pourrez rouvrir le comptage si besoin.'],
    confirm: 'Clôturer le comptage',
  })
  if (ok) await move('close', 'Comptage clôturé. Passez à la validation.')
}
async function reopen() {
  const ok = await askConfirm({
    title: 'Rouvrir le comptage ?',
    points: ["Les équipes pourront à nouveau compter depuis l'application.", 'Les signalements déjà faits sont conservés.'],
    confirm: 'Rouvrir le comptage',
  })
  if (ok) await move('reopen', 'Comptage rouvert.')
}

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
  if (!c.value) return
  if (!(await askConfirm({ title: 'Supprimer cet inventaire ?', subjects: [c.value.name], message: 'Le stock importé, les équipes et leurs zones seront supprimés. Cette action est définitive.', confirm: "Supprimer l'inventaire", danger: true }))) return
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
      <header class="row between" style="margin: 10px 0 12px; gap: 12px; align-items: flex-start">
        <div>
          <h1 style="margin: 0">{{ c.name }}</h1>
          <p class="muted small" style="margin: 6px 0 0">
            {{ c.garages.map((g) => g.name).join(' · ') }}
            <template v-if="c.scheduled_on"> · prévu le {{ new Date(c.scheduled_on).toLocaleDateString('fr-FR') }}</template>
          </p>
        </div>
        <div class="row" style="gap: 8px; flex-wrap: wrap; justify-content: flex-end">
          <button v-if="c.status !== 'draft' && canDeclare" type="button" class="btn btn-sm" :disabled="exporting" @click="exp('export')">Exporter en Excel</button>
          <button v-if="c.status === 'draft' && canManage" type="button" class="btn btn-sm btn-danger" @click="remove">Supprimer l'inventaire</button>
        </div>
      </header>

      <!-- les trois étapes : où on en est, et de quoi passer à la suite -->
      <nav class="steps" aria-label="Étapes de l'inventaire">
        <button
          v-for="s in steps"
          :key="s.key"
          type="button"
          class="step"
          :class="[s.state, { on: tab === s.key }]"
          :disabled="!s.open"
          :aria-current="tab === s.key ? 'step' : undefined"
          @click="tab = s.key"
        >
          <span class="num" aria-hidden="true">{{ s.state === 'done' ? '✓' : s.n }}</span>
          <span class="col" style="gap: 1px; align-items: flex-start; min-width: 0">
            <span class="step-l">{{ s.label }} <span class="step-s">{{ STATE_LABEL[s.state] }}</span></span>
            <span class="small muted step-h">{{ s.hint }}</span>
          </span>
        </button>
        <button v-if="canManage" type="button" class="step log" :class="{ on: tab === 'log' }" @click="tab = 'log'">Journal</button>
      </nav>

      <section class="next" :class="c.status" aria-live="polite">
        <template v-if="c.status === 'draft'">
          <div class="col" style="gap: 2px">
            <strong>Étape 1 : préparez l'inventaire</strong>
            <span class="small">{{ canManage ? "Importez le stock attendu et donnez une équipe à chaque zone. Ouvrez ensuite le comptage : les équipes compteront depuis l'application." : "Le responsable prépare l'inventaire. Le comptage n'est pas encore ouvert." }}</span>
          </div>
          <div v-if="canManage" class="col" style="gap: 4px; align-items: flex-end">
            <button type="button" class="btn btn-primary" :disabled="busy || !c.teams.length" @click="start">Ouvrir le comptage</button>
            <span v-if="!c.teams.length" class="small muted">Créez d'abord au moins une équipe.</span>
          </div>
        </template>
        <template v-else-if="c.status === 'counting'">
          <div class="col" style="gap: 2px">
            <strong>Étape 2 : comptage ouvert depuis le {{ fmt(c.counting_started_at) }}</strong>
            <span class="small">{{ canManage ? 'Les équipes comptent depuis l\'application. Quand toutes les zones sont comptées, clôturez le comptage pour relever les anomalies.' : 'Les équipes comptent. Les anomalies seront à signaler après la clôture du comptage.' }}</span>
          </div>
          <button v-if="canManage" type="button" class="btn btn-primary" :disabled="busy" @click="close">Clôturer le comptage</button>
        </template>
        <template v-else-if="c.status === 'validating'">
          <div class="col" style="gap: 2px">
            <strong>Étape 3 : {{ c.unresolved_count ? `${n(c.unresolved_count, 'anomalie', 'anomalies')} à signaler` : c.anomalies_count ? 'toutes les anomalies sont signalées' : 'aucune anomalie' }}</strong>
            <span class="small">
              Comptage clôturé le {{ fmt(c.counting_closed_at) }}<template v-if="c.counting_closed_by"> par {{ c.counting_closed_by }}</template>.
              {{ c.unresolved_count ? "Signalez chaque anomalie (OR en cours, atelier, autre site...), puis validez l'inventaire." : canManage ? "Vous pouvez valider l'inventaire." : "Le responsable peut valider l'inventaire." }}
            </span>
          </div>
          <div v-if="canManage" class="row" style="gap: 8px; flex-wrap: nowrap">
            <button type="button" class="btn" :disabled="busy" @click="reopen">Rouvrir le comptage</button>
            <button type="button" class="btn btn-primary" :disabled="busy" @click="openValidate">Valider l'inventaire</button>
          </div>
        </template>
        <template v-else>
          <div class="col" style="gap: 2px">
            <strong>Inventaire validé{{ c.with_reserves ? ' avec réserves' : '' }}</strong>
            <span class="small">
              Le {{ fmt(c.validated_at) }}<template v-if="c.validated_by"> par {{ c.validated_by }}</template>. Il ne peut plus être modifié.
              <template v-if="c.reserves"><br />Réserves : {{ c.reserves }}</template>
            </span>
          </div>
          <button v-if="canDeclare" type="button" class="btn btn-primary" :disabled="exporting" @click="exp('pv')">Télécharger le procès-verbal</button>
        </template>
      </section>

      <CampaignPrep v-if="tab === 'prep'" :campaign="c" :can-manage="canManage" @changed="load()" @coverage="coverage = $event" />
      <CampaignProgress v-else-if="tab === 'count'" :campaign="c" />
      <CampaignValidation v-else-if="tab === 'validation'" :key="c.status" :campaign="c" :can-declare="canDeclare" @changed="load()" />
      <CampaignRemarks v-if="(tab === 'count' || tab === 'validation') && c.remarks_count" :campaign="c" style="margin-top: 14px" />
      <section v-else-if="tab === 'log'" class="card"><ActivityLog subject-type="InventoryCampaign" :subject-id="c.id" /></section>
    </template>

    <AppModal v-if="validating && c" title="Valider l'inventaire" @close="validating = false">
      <div class="col" style="gap: 12px">
        <p style="margin: 0">
          {{ n(c.totals?.expected ?? c.expected_count, 'véhicule attendu', 'véhicules attendus') }}, {{ n(c.totals?.conform ?? 0, 'conforme', 'conformes') }}, {{ n(c.anomalies_count, 'anomalie', 'anomalies') }}<template v-if="c.unresolved_count">, dont <strong>{{ c.unresolved_count }} à signaler</strong></template>.
        </p>
        <ul class="small muted" style="margin: 0; padding-left: 18px">
          <li>L'inventaire sera verrouillé : plus aucun comptage ni signalement.</li>
          <li>Les véhicules signalés « À ajouter au stock » seront créés.</li>
          <li>Le procès-verbal (PDF) sera disponible.</li>
        </ul>
        <p v-if="c.unresolved_count" class="alert alert-warn" style="margin: 0">Il reste {{ n(c.unresolved_count, 'anomalie', 'anomalies') }} à signaler : l'inventaire ne peut être validé qu'avec réserves.</p>
        <label class="chk"><input v-model="vform.with_reserves" type="checkbox" :disabled="!!c.unresolved_count" /> Valider avec réserves</label>
        <label v-if="vform.with_reserves" class="lbl">Réserves (reprises sur le procès-verbal) <textarea v-model="vform.reserves" class="f" rows="4" maxlength="5000" placeholder="Ex. 3 VO non retrouvés, recherche en cours avec le site de St Lo." /></label>
      </div>
      <template #footer>
        <button type="button" class="btn" @click="validating = false">Annuler</button>
        <button type="button" class="btn btn-primary" :disabled="busy || (vform.with_reserves && !vform.reserves.trim())" @click="validate">{{ vform.with_reserves ? 'Valider avec réserves' : "Valider l'inventaire" }}</button>
      </template>
    </AppModal>
  </div>
</template>

<style scoped>
.steps {
  display: flex;
  gap: 8px;
  align-items: stretch;
  flex-wrap: wrap;
}
.step {
  flex: 1 1 200px;
  display: flex;
  align-items: center;
  gap: 10px;
  text-align: left;
  font: inherit;
  color: #111;
  background: #fff;
  border: 1px solid #e3e3e3;
  border-radius: 10px;
  padding: 9px 12px;
  cursor: pointer;
  min-width: 0;
}
.step:disabled {
  cursor: default;
  background: transparent;
  color: #8a8a8a;
}
.step.on {
  border-color: #111;
  box-shadow: inset 0 0 0 1px #111;
}
.step.log {
  flex: 0 0 auto;
  justify-content: center;
  color: #555;
}
.num {
  flex: none;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  display: grid;
  place-items: center;
  font-size: 13px;
  font-weight: 700;
  background: #ececec;
  color: #555;
}
.step.current .num {
  background: #111;
  color: #fff;
}
.step.done .num {
  background: #d9f2e4;
  color: #1e7a50;
}
.step-l {
  font-weight: 600;
}
.step-s {
  font-weight: 500;
  font-size: 12px;
  color: #616161;
  margin-left: 4px;
}
.step.current .step-s {
  color: #00428a;
}
.step.done .step-s {
  color: #1e7a50;
}
.step-h {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}
.next {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
  margin: 10px 0 14px;
  padding: 12px 14px;
  border-radius: 10px;
  background: #eef4fb;
  border: 1px solid #d5e3f3;
}
.next > .col {
  flex: 1 1 320px;
}
.next.validating {
  background: #fff8ea;
  border-color: #f1e0b8;
}
.next.validated {
  background: #edf8f1;
  border-color: #cfe9da;
}
</style>
