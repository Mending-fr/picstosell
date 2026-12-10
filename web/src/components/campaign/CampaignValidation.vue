<script setup lang="ts">
// Validation d'un inventaire complet : chaque anomalie relevée à la clôture est signalée par un responsable
// (OR en cours, VR chez un client, transfert…), avec référence, commentaire et pièce jointe. Tout est journalisé.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { get, post, put, del, errorMessage } from '../../api'
import { askConfirm } from '../../confirm'
import { toast } from '../../session'
import AppModal from '../AppModal.vue'
import type { Anomaly, AnomalyKind, Campaign, CampaignTotals, VehicleType } from '../../types'

const props = defineProps<{ campaign: Campaign; canDeclare: boolean }>()
const emit = defineEmits<{ changed: [] }>()

const editable = computed(() => props.campaign.status === 'validating' && props.canDeclare)
const list = ref<Anomaly[] | null>(null)
const totals = ref<CampaignTotals | null>(null)
const kinds = ref<{ key: AnomalyKind; label: string }[]>([])
const error = ref('')
const filter = reactive({ kind: '' as AnomalyKind | '', state: '' as '' | 'open' | 'resolved', garage_id: '' as number | '' })

async function load(refresh = false) {
  error.value = ''
  const q = new URLSearchParams()
  if (filter.kind) q.set('kind', filter.kind)
  if (filter.state) q.set('state', filter.state)
  if (filter.garage_id) q.set('garage_id', String(filter.garage_id))
  if (refresh) q.set('refresh', '1')
  try {
    const r = await get<{ data: Anomaly[]; totals: CampaignTotals; kinds: { key: AnomalyKind; label: string }[] }>(`/campaigns/${props.campaign.id}/anomalies?${q}`)
    list.value = r.data
    totals.value = r.totals
    kinds.value = r.kinds
    selected.value = selected.value.filter((id) => r.data.some((a) => a.id === id))
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(() => load())
watch(filter, () => load())

const fmt = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) : '')

/** Ce qu'on sait de l'anomalie, en une ligne. */
function context(a: Anomaly): string {
  const d = a.details
  const lr = d.last_read
  const where = lr ? [lr.garage, lr.location, lr.zone].filter(Boolean).join(' · ') : ''
  switch (a.kind) {
    case 'missing':
      return `Attendu${d.dms_location ? ` (lieu dans le DMS : ${d.dms_location})` : ''}, mais pas compté.`
    case 'other_site':
      return `Compté sur un autre site : ${where}, le ${fmt(lr?.at)} par ${lr?.user ?? '?'}.`
    case 'wrong_zone':
      return `${d.type} compté dans une zone réservée aux ${(d.zone_types ?? []).join(', ')} : ${where}.`
    case 'not_in_stock':
      return lr ? `Compté à ${where} le ${fmt(lr.at)}, mais absent du stock attendu.` : 'Compté, mais absent du stock attendu.'
    case 'id_mismatch':
      return `VIN ${d.vin} lu avec la plaque ${d.plate} : ils ne désignent pas le même véhicule.`
    case 'uncertain':
      return 'Plaque ou VIN lu peu nettement : à confirmer.'
  }
  return ''
}

// ---------- signaler ----------
const editing = ref<Anomaly | null>(null)
const form = reactive({ outcome: '', reference: '', comment: '', vehicle_type: '' as VehicleType | '' })
const busy = ref(false)
function openResolve(a: Anomaly) {
  editing.value = a
  form.outcome = a.resolution?.outcome ?? a.outcomes[0]?.key ?? ''
  form.reference = a.resolution?.reference ?? ''
  form.comment = a.resolution?.comment ?? ''
  form.vehicle_type = a.resolution?.vehicle_type ?? ''
}
async function saveResolve() {
  const a = editing.value
  if (!a) return
  busy.value = true
  try {
    const n = await put<Anomaly>(`/campaigns/${props.campaign.id}/anomalies/${a.id}/resolution`, {
      outcome: form.outcome,
      reference: form.reference.trim() || null,
      comment: form.comment.trim() || null,
      vehicle_type: form.vehicle_type || null,
    })
    replace(n)
    editing.value = null
    toast('Anomalie signalée.')
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}
async function clearResolve(a: Anomaly) {
  if (!(await askConfirm({ title: 'Retirer ce signalement ?', message: "L'anomalie redevient à signaler.", confirm: 'Retirer le signalement', danger: true }))) return
  try {
    await del(`/campaigns/${props.campaign.id}/anomalies/${a.id}/resolution`)
    replace({ ...a, resolution: null })
    load()
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
function replace(n: Anomaly | null) {
  if (!n || !list.value) return
  list.value = list.value.map((x) => (x.id === n.id ? n : x))
}

// pièce jointe (bon d'OR, contrat de prêt)
const attachFor = ref<Anomaly | null>(null)
const attachInput = ref<HTMLInputElement | null>(null)
function pickAttachment(a: Anomaly) {
  attachFor.value = a
  attachInput.value?.click()
}
async function sendAttachment(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0]
  const a = attachFor.value
  if (!f || !a) return
  const fd = new FormData()
  fd.append('file', f)
  fd.append('kind', a.resolution?.outcome === 'repair_order' ? 'repair_order' : a.resolution?.outcome === 'customer_rental' ? 'rental_contract' : 'other')
  try {
    replace(await post<Anomaly>(`/campaigns/${props.campaign.id}/anomalies/${a.id}/attachments`, fd))
    toast('Document joint.')
  } catch (err) {
    toast(errorMessage(err), 'error')
  } finally {
    if (attachInput.value) attachInput.value.value = ''
  }
}

// ---------- signalement en lot ----------
const selected = ref<number[]>([])
const bulkOpen = ref(false)
const bulk = reactive({ outcome: '', reference: '', comment: '' })
const bulkOutcomes = computed(() => {
  const sel = (list.value ?? []).filter((a) => selected.value.includes(a.id))
  if (!sel.length) return []
  return sel[0].outcomes.filter((o) => sel.every((a) => a.outcomes.some((x) => x.key === o.key)))
})
function openBulk() {
  bulk.outcome = bulkOutcomes.value[0]?.key ?? ''
  bulk.reference = ''
  bulk.comment = ''
  bulkOpen.value = true
}
async function saveBulk() {
  busy.value = true
  try {
    const r = await post<{ updated: number }>(`/campaigns/${props.campaign.id}/anomalies/bulk`, { ids: selected.value, outcome: bulk.outcome, reference: bulk.reference.trim() || null, comment: bulk.comment.trim() || null })
    toast(r.updated > 1 ? `${r.updated} anomalies signalées.` : 'Anomalie signalée.')
    bulkOpen.value = false
    selected.value = []
    load()
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

// ---------- liste d'OR ou de VR (CSV) ----------
const refInput = ref<HTMLInputElement | null>(null)
const refKind = ref<'repair_orders' | 'rentals'>('repair_orders')
const suggestions = ref<{ anomaly_id: number; vehicle: string; plate: string | null; vin: string | null; outcome: string; outcome_label: string; reference: string | null }[] | null>(null)
function pickReference(kind: 'repair_orders' | 'rentals') {
  refKind.value = kind
  refInput.value?.click()
}
async function sendReference(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0]
  if (!f) return
  const fd = new FormData()
  fd.append('file', f)
  fd.append('kind', refKind.value)
  try {
    const r = await post<{ rows: number; suggestions: NonNullable<typeof suggestions.value> }>(`/campaigns/${props.campaign.id}/references`, fd)
    suggestions.value = r.suggestions
    if (!r.suggestions.length) toast(`${r.rows} ligne(s) lues : aucune ne correspond à un véhicule manquant.`)
  } catch (err) {
    toast(errorMessage(err), 'error')
  } finally {
    if (refInput.value) refInput.value.value = ''
  }
}
async function acceptSuggestions() {
  if (!suggestions.value) return
  busy.value = true
  try {
    for (const s of suggestions.value) {
      await put(`/campaigns/${props.campaign.id}/anomalies/${s.anomaly_id}/resolution`, { outcome: s.outcome, reference: s.reference })
    }
    toast(suggestions.value.length > 1 ? `${suggestions.value.length} anomalies signalées.` : 'Anomalie signalée.')
    suggestions.value = null
    load()
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}

const KIND_ICON: Record<AnomalyKind, string> = { missing: '!', other_site: '⇄', not_in_stock: '+', wrong_zone: '↔', id_mismatch: '≠', uncertain: '?' }
</script>

<template>
  <div class="col" style="gap: 14px">
    <section v-if="totals" class="card">
      <div class="kpis">
        <div><span class="big">{{ totals.expected }}</span><span class="muted">véhicules attendus</span></div>
        <div><span class="big">{{ totals.conform }}</span><span class="muted">conformes (comptés au bon endroit)</span></div>
        <div><span class="big">{{ totals.anomalies }}</span><span class="muted">anomalies</span></div>
        <div><span class="big" :style="{ color: totals.unresolved ? 'var(--amber-ink)' : '#1e7a50' }">{{ totals.unresolved }}</span><span class="muted">à signaler</span></div>
      </div>
      <div class="row" style="gap: 8px">
        <button v-for="k in kinds" :key="k.key" type="button" class="chipf" :class="{ on: filter.kind === k.key }" @click="filter.kind = filter.kind === k.key ? '' : k.key">
          {{ k.label }} <strong>{{ totals.by_kind[k.key] ?? 0 }}</strong>
        </button>
      </div>
    </section>

    <div class="row between" style="gap: 8px">
      <div class="row" style="gap: 8px">
        <select v-model="filter.state" class="f f-sm" style="width: auto" aria-label="État">
          <option value="">Toutes les anomalies</option>
          <option value="open">À signaler</option>
          <option value="resolved">Signalées</option>
        </select>
        <select v-if="campaign.garages.length > 1" v-model="filter.garage_id" class="f f-sm" style="width: auto" aria-label="Garage">
          <option value="">Tous les garages</option>
          <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
        </select>
        <button v-if="campaign.status === 'validating'" type="button" class="btn btn-sm" title="Tient compte des comptages reçus depuis la clôture" @click="load(true)">Actualiser les anomalies</button>
      </div>
      <div v-if="editable" class="row" style="gap: 8px">
        <span v-if="selected.length && !bulkOutcomes.length" class="small muted">Ces anomalies n'ont pas d'explication commune : signalez-les une par une.</span>
        <button type="button" class="btn btn-sm btn-primary" :disabled="!selected.length || !bulkOutcomes.length" :title="selected.length ? undefined : 'Cochez des anomalies dans la liste pour les signaler ensemble'" @click="openBulk">
          {{ selected.length ? `Signaler la sélection (${selected.length})` : 'Signaler la sélection' }}
        </button>
      </div>
    </div>

    <section v-if="editable && (totals?.by_kind.missing ?? 0) > 0" class="helper">
      <input ref="refInput" type="file" accept=".csv,.txt,text/csv" hidden @change="sendReference" />
      <span class="small"><strong>Gagnez du temps :</strong> importez une liste d'Eris Motors (CSV). Les véhicules manquants qui y figurent vous sont proposés avec leur signalement.</span>
      <span class="row" style="gap: 8px; flex-wrap: nowrap">
        <button type="button" class="btn btn-sm" @click="pickReference('repair_orders')">Importer les OR en cours</button>
        <button type="button" class="btn btn-sm" @click="pickReference('rentals')">Importer les VR chez les clients</button>
      </span>
    </section>

    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load()">Réessayer</button></p>
    <input ref="attachInput" type="file" accept="image/*,.pdf" hidden @change="sendAttachment" />

    <div class="table-wrap">
      <table class="t">
        <thead>
          <tr>
            <th v-if="editable" style="width: 32px"><span class="sr-only">Sélection</span></th>
            <th>Anomalie</th>
            <th>Véhicule</th>
            <th>Constat</th>
            <th>Signalement</th>
            <th><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!list && !error"><td colspan="6"><span class="skel" style="display: block; width: 260px; height: 14px" /></td></tr>
          <tr v-for="a in list ?? []" :key="a.id" :class="{ done: !!a.resolution }">
            <td v-if="editable"><input v-model="selected" type="checkbox" :value="a.id" :aria-label="`Sélectionner ${a.vehicle?.label ?? a.identifier}`" /></td>
            <td><span class="kind" :class="a.kind" aria-hidden="true">{{ KIND_ICON[a.kind] }}</span> {{ a.kind_label }}<br /><span class="small muted">{{ a.garage }}</span></td>
            <td>
              <template v-if="a.vehicle">
                <RouterLink :to="`/vehicles/${a.vehicle.id}`" class="car-link">{{ a.vehicle.label }}</RouterLink> <span class="vt">{{ a.vehicle.type }}</span>
                <br /><span class="small muted">{{ [a.vehicle.plate, a.vehicle.vin, a.vehicle.dms_dossier ? `dossier ${a.vehicle.dms_dossier}` : null].filter(Boolean).join(' · ') }}</span>
              </template>
              <template v-else><strong>{{ a.identifier }}</strong><br /><span class="small muted">Absent du stock attendu</span></template>
            </td>
            <td class="small" style="max-width: 320px; min-width: 220px; white-space: normal">{{ context(a) }}</td>
            <td>
              <template v-if="a.resolution">
                <strong>{{ a.resolution.outcome_label }}</strong><span v-if="a.resolution.reference"> · {{ a.resolution.reference }}</span>
                <br /><span class="small muted">{{ a.resolution.user }} · {{ fmt(a.resolution.updated_at) }}</span>
                <span v-if="a.resolution.comment" class="small"><br />{{ a.resolution.comment }}</span>
                <span v-for="f in a.resolution.attachments" :key="f.id" class="small"><br /><a :href="f.url ?? undefined" target="_blank" rel="noopener">{{ f.name }}</a></span>
              </template>
              <span v-else class="small" style="color: var(--amber-ink); font-weight: 600">À signaler</span>
            </td>
            <td style="text-align: right; white-space: nowrap">
              <template v-if="editable">
                <button type="button" class="btn-link" @click="openResolve(a)">{{ a.resolution ? 'Modifier' : 'Signaler' }}</button>
                <template v-if="a.resolution">
                  <br /><button type="button" class="btn-link" @click="pickAttachment(a)">Joindre un document</button>
                  <br /><button type="button" class="btn-link danger" @click="clearResolve(a)">Retirer le signalement</button>
                </template>
              </template>
            </td>
          </tr>
          <tr v-if="list && !list.length"><td colspan="6" class="muted">{{ filter.kind || filter.state ? 'Aucune anomalie ne correspond à ces filtres.' : 'Aucune anomalie : tous les véhicules attendus ont été comptés au bon endroit.' }}</td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <AppModal v-if="editing" :title="`${editing.resolution ? 'Modifier le signalement' : 'Signaler'} : ${editing.kind_label} · ${editing.vehicle?.label ?? editing.identifier}`" @close="editing = null">
    <div class="col" style="gap: 14px">
      <p class="small muted" style="margin: 0">{{ context(editing) }}</p>
      <fieldset class="box">
        <legend>Explication</legend>
        <label v-for="o in editing.outcomes" :key="o.key" class="chk"><input v-model="form.outcome" type="radio" :value="o.key" /> {{ o.label }}</label>
      </fieldset>
      <label v-if="form.outcome === 'add_to_stock'" class="lbl" style="max-width: 260px">
        Type du véhicule à ajouter
        <select v-model="form.vehicle_type" class="f">
          <option value="">Choisir</option>
          <option v-for="t in ['VN', 'VO', 'VR', 'VD']" :key="t" :value="t">{{ t }}</option>
        </select>
      </label>
      <label class="lbl" style="max-width: 320px">
        Référence <span class="muted" style="font-weight: 400">(n° d'OR, de contrat…, facultatif)</span>
        <input v-model="form.reference" class="f" maxlength="80" />
      </label>
      <label class="lbl">Commentaire <span class="muted" style="font-weight: 400">(facultatif)</span><textarea v-model="form.comment" class="f" rows="3" maxlength="2000" /></label>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="editing = null">Annuler</button>
      <button type="button" class="btn btn-primary" :disabled="busy || !form.outcome" @click="saveResolve"><span v-if="busy" class="spinner" aria-hidden="true" />Enregistrer le signalement</button>
    </template>
  </AppModal>

  <AppModal v-if="bulkOpen" :title="selected.length > 1 ? `Signaler ${selected.length} anomalies ensemble` : 'Signaler 1 anomalie'" @close="bulkOpen = false">
    <div class="col" style="gap: 14px">
      <fieldset class="box">
        <legend>Explication commune</legend>
        <label v-for="o in bulkOutcomes" :key="o.key" class="chk"><input v-model="bulk.outcome" type="radio" :value="o.key" /> {{ o.label }}</label>
      </fieldset>
      <label class="lbl" style="max-width: 320px">Référence <span class="muted" style="font-weight: 400">(facultatif)</span><input v-model="bulk.reference" class="f" maxlength="80" /></label>
      <label class="lbl">Commentaire <span class="muted" style="font-weight: 400">(facultatif)</span><textarea v-model="bulk.comment" class="f" rows="2" maxlength="2000" /></label>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="bulkOpen = false">Annuler</button>
      <button type="button" class="btn btn-primary" :disabled="busy || !bulk.outcome" @click="saveBulk">Enregistrer le signalement</button>
    </template>
  </AppModal>

  <AppModal v-if="suggestions && suggestions.length" title="Correspondances trouvées" wide @close="suggestions = null">
    <p class="small muted" style="margin-top: 0">Ces véhicules manquants figurent dans la liste importée. Vérifiez, puis enregistrez les signalements proposés.</p>
    <table class="t">
      <thead><tr><th>Véhicule</th><th>Plaque / VIN</th><th>Signalement proposé</th><th>Référence</th></tr></thead>
      <tbody>
        <tr v-for="s in suggestions" :key="s.anomaly_id"><td>{{ s.vehicle }}</td><td class="small">{{ s.plate ?? s.vin }}</td><td>{{ s.outcome_label }}</td><td>{{ s.reference ?? '–' }}</td></tr>
      </tbody>
    </table>
    <template #footer>
      <button type="button" class="btn" @click="suggestions = null">Ne rien enregistrer</button>
      <button type="button" class="btn btn-primary" :disabled="busy" @click="acceptSuggestions">{{ suggestions.length > 1 ? `Enregistrer les ${suggestions.length} signalements` : 'Enregistrer le signalement' }}</button>
    </template>
  </AppModal>
</template>

<style scoped>
.helper {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  padding: 8px 12px;
  border: 1px dashed #d0d0d0;
  border-radius: 10px;
}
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
.chipf {
  border: 1px solid #d4d4d4;
  background: #fff;
  border-radius: 999px;
  padding: 4px 10px;
  font: inherit;
  font-size: 13px;
  cursor: pointer;
}
.chipf.on {
  background: #303030;
  color: #fff;
  border-color: #303030;
}
.kind {
  display: inline-grid;
  place-items: center;
  width: 20px;
  height: 20px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  background: #fde7e7;
  color: #b3261e;
}
.kind.other_site,
.kind.wrong_zone {
  background: #fff1d6;
  color: #7a4f00;
}
.kind.not_in_stock,
.kind.uncertain {
  background: #e0f0ff;
  color: #00527c;
}
tr.done td {
  background: #fafdfb;
}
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
