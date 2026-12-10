<script setup lang="ts">
// Préparation d'un inventaire complet : stock attendu (import du fichier du DMS) et équipes avec leurs zones.
import { computed, onMounted, reactive, ref } from 'vue'
import { ApiError, del, get, post, put, errorMessage } from '../../api'
import { toast } from '../../session'
import AppModal from '../AppModal.vue'
import ExpectedList from './ExpectedList.vue'
import type { Campaign, CampaignTeam, ImportPreview, InventoryLocation, VehicleType } from '../../types'

const props = defineProps<{ campaign: Campaign; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()

const draft = computed(() => props.campaign.status === 'draft')
const locked = computed(() => props.campaign.status === 'validated')
const garageName = (id: number) => props.campaign.garages.find((g) => g.id === id)?.name ?? `Garage ${id}`

// ---------- stock attendu ----------
const byGarage = computed(() =>
  props.campaign.garages.map((g) => {
    const rows = props.campaign.expected_by_garage.filter((r) => r.garage_id === g.id)
    return { ...g, total: rows.reduce((n, r) => n + r.count, 0), rows }
  }),
)
const listOpen = ref(false)

// ---------- import du fichier ----------
const fileInput = ref<HTMLInputElement | null>(null)
const forcedType = ref<VehicleType | ''>('')
const uploading = ref(false)
const preview = ref<ImportPreview | null>(null)
const mapping = reactive<Record<string, { garage_id: number | null; location_id: number | null }>>({})
const applying = ref(false)

async function upload(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0]
  if (!f) return
  const fd = new FormData()
  fd.append('file', f)
  if (forcedType.value) fd.append('type', forcedType.value)
  uploading.value = true
  try {
    setPreview(await post<ImportPreview>(`/campaigns/${props.campaign.id}/imports`, fd))
    emit('changed')
  } catch (err) {
    toast(err instanceof ApiError && err.field('file') ? err.field('file')! : errorMessage(err), 'error')
  } finally {
    uploading.value = false
    if (fileInput.value) fileInput.value.value = ''
  }
}
function setPreview(p: ImportPreview) {
  preview.value = p
  for (const k of Object.keys(mapping)) delete mapping[k]
  const single = props.campaign.garages.length === 1 ? props.campaign.garages[0].id : null
  for (const l of p.locations) mapping[l.label] = { garage_id: l.garage_id ?? single, location_id: l.location_id }
}
async function openPreview(id: number) {
  try {
    setPreview(await get<ImportPreview>(`/campaigns/${props.campaign.id}/imports/${id}`))
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
const unmappedCount = computed(() => (preview.value?.locations ?? []).filter((l) => !mapping[l.label]?.garage_id).reduce((n, l) => n + l.count, 0))
async function apply() {
  if (!preview.value) return
  if (unmappedCount.value && !window.confirm(`${unmappedCount.value} ligne(s) ont un lieu sans garage : elles seront ignorées. Continuer ?`)) return
  applying.value = true
  try {
    const mappings = Object.entries(mapping)
      .filter(([, m]) => m.garage_id)
      .map(([label, m]) => ({ label, garage_id: m.garage_id, location_id: m.location_id }))
    const r = await post<{ stats: { created: number; updated: number; skipped: number; type_changed: number; skipped_lines: { line: number; message: string }[] } }>(
      `/campaigns/${props.campaign.id}/imports/${preview.value.id}/apply`,
      { mappings },
    )
    const s = r.stats
    toast(`Stock importé : ${s.created} créé(s), ${s.updated} mis à jour${s.skipped ? `, ${s.skipped} ignoré(s)` : ''}.`)
    preview.value = null
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    applying.value = false
  }
}
async function cancelPreview() {
  if (!preview.value) return
  try {
    await del(`/campaigns/${props.campaign.id}/imports/${preview.value.id}`)
  } catch {
    /* déjà traité */
  }
  preview.value = null
  emit('changed')
}

// ---------- équipes ----------
interface Setup {
  people: { id: number; name: string; role_label: string; garage_ids: number[]; pending?: boolean }[]
  locations: Record<number, InventoryLocation[]>
  garages: { id: number; name: string }[]
}
const setup = ref<Setup | null>(null)
async function loadSetup() {
  if (!props.canManage) return
  try {
    setup.value = await get<Setup>(`/campaigns/${props.campaign.id}/setup`)
  } catch {
    setup.value = null
  }
}
onMounted(loadSetup)

const teamOpen = ref<CampaignTeam | 'new' | null>(null)
const teamForm = reactive({ name: '', member_ids: [] as number[], assignments: [] as { garage_id: number; location_id: number | null; zone_id: number | null }[] })
const teamBusy = ref(false)
function openTeam(t: CampaignTeam | 'new') {
  teamOpen.value = t
  if (t === 'new') {
    teamForm.name = `Équipe ${props.campaign.teams.length + 1}`
    teamForm.member_ids = []
    teamForm.assignments = []
  } else {
    teamForm.name = t.name
    teamForm.member_ids = t.members.map((m) => m.id)
    teamForm.assignments = t.assignments.map((a) => ({ garage_id: a.garage_id, location_id: a.zone_id ? null : a.location_id, zone_id: a.zone_id }))
  }
  if (!setup.value) loadSetup()
  personForm.open = false
  placeForm.open = false
  created.value = []
}

// ---------- créer une personne sans quitter la fenêtre : compte immédiat, lien d'activation ----------
const personForm = reactive({ open: false, name: '', role: 'counter' as 'counter' | 'declarant', garage_id: 0, email: '', error: '', busy: false })
/** Comptes créés dans cette fenêtre, avec leur lien d'activation à transmettre. */
const created = ref<{ name: string; link: string; emailed: boolean }[]>([])
function startPerson() {
  Object.assign(personForm, { open: true, name: '', role: 'counter', garage_id: props.campaign.garages[0]?.id ?? 0, email: '', error: '' })
}
async function createPerson() {
  personForm.error = ''
  if (!personForm.name.trim()) {
    personForm.error = 'Indiquez le prénom et le nom.'
    return
  }
  personForm.busy = true
  try {
    const r = await post<{ person: Setup['people'][number]; invitation: { link: string; email: string | null } }>(`/campaigns/${props.campaign.id}/people`, {
      name: personForm.name.trim(),
      role: personForm.role,
      garage_id: personForm.garage_id,
      email: personForm.email.trim() || null,
    })
    if (setup.value) setup.value.people = [...setup.value.people, r.person].sort((a, b) => a.name.localeCompare(b.name))
    if (!teamForm.member_ids.includes(r.person.id)) teamForm.member_ids.push(r.person.id)
    created.value.push({ name: r.person.name, link: r.invitation.link, emailed: !!r.invitation.email })
    personForm.open = false
  } catch (e) {
    personForm.error = e instanceof ApiError && e.status === 422 && Object.keys(e.errors).length ? Object.values(e.errors)[0][0] : errorMessage(e)
  } finally {
    personForm.busy = false
  }
}
async function copyLink(link: string) {
  try {
    await navigator.clipboard.writeText(link)
    toast('Lien copié.')
  } catch {
    window.prompt('Copiez le lien :', link)
  }
}

// ---------- créer un lieu sans quitter la fenêtre : ajouté aussitôt aux zones de l'équipe ----------
const placeForm = reactive({ open: false, garage_id: 0, name: '', zones: '', error: '', busy: false })
function startPlace() {
  Object.assign(placeForm, { open: true, garage_id: props.campaign.garages[0]?.id ?? 0, name: '', zones: '', error: '' })
}
async function createPlace() {
  placeForm.error = ''
  if (!placeForm.name.trim()) {
    placeForm.error = 'Donnez un nom au lieu.'
    return
  }
  placeForm.busy = true
  try {
    const zones = placeForm.zones.split(',').map((z) => z.trim()).filter(Boolean).map((name) => ({ name }))
    const loc = await post<InventoryLocation>(`/campaigns/${props.campaign.id}/locations`, { garage_id: placeForm.garage_id, name: placeForm.name.trim(), zones })
    if (setup.value) setup.value.locations = { ...setup.value.locations, [placeForm.garage_id]: [...(setup.value.locations[placeForm.garage_id] ?? []), loc] }
    teamForm.assignments.push({ garage_id: placeForm.garage_id, location_id: loc.id, zone_id: null })
    toast(`${loc.name} est créé et ajouté aux zones de l'équipe.`)
    placeForm.open = false
  } catch (e) {
    placeForm.error = e instanceof ApiError && e.status === 422 && Object.keys(e.errors).length ? Object.values(e.errors)[0][0] : errorMessage(e)
  } finally {
    placeForm.busy = false
  }
}
/** Choix « lieu entier » ou « zone » d'un garage, en une seule liste. */
function placeOptions(garageId: number) {
  const out: { value: string; label: string }[] = [{ value: '', label: 'Tout le garage' }]
  for (const l of setup.value?.locations[garageId] ?? []) {
    out.push({ value: `l${l.id}`, label: `${l.name} (lieu entier)` })
    for (const z of l.zones ?? []) out.push({ value: `z${z.id}`, label: `${l.name} · ${z.name}${z.vehicle_types.length ? ` (${z.vehicle_types.join(', ')})` : ''}` })
  }
  return out
}
function placeValue(a: { location_id: number | null; zone_id: number | null }) {
  return a.zone_id ? `z${a.zone_id}` : a.location_id ? `l${a.location_id}` : ''
}
function setPlace(a: { location_id: number | null; zone_id: number | null }, v: string) {
  a.zone_id = v.startsWith('z') ? Number(v.slice(1)) : null
  a.location_id = v.startsWith('l') ? Number(v.slice(1)) : null
}
function addAssignment() {
  teamForm.assignments.push({ garage_id: props.campaign.garages[0].id, location_id: null, zone_id: null })
}
async function saveTeam() {
  if (!teamForm.member_ids.length) return toast("Ajoutez au moins une personne à l'équipe.", 'error')
  teamBusy.value = true
  try {
    const body = { name: teamForm.name.trim() || 'Équipe', member_ids: teamForm.member_ids, assignments: teamForm.assignments }
    if (teamOpen.value === 'new') await post(`/campaigns/${props.campaign.id}/teams`, body)
    else if (teamOpen.value) await put(`/campaigns/${props.campaign.id}/teams/${teamOpen.value.id}`, body)
    toast('Équipe enregistrée.')
    teamOpen.value = null
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    teamBusy.value = false
  }
}
async function removeTeam(t: CampaignTeam) {
  if (!window.confirm(`Supprimer ${t.name} ? Les lectures déjà faites sont conservées.`)) return
  try {
    await del(`/campaigns/${props.campaign.id}/teams/${t.id}`)
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
const fmtDate = (d: string | null) => (d ? new Date(d).toLocaleDateString('fr-FR') : '–')
</script>

<template>
  <div class="col" style="gap: 18px">
    <!-- stock attendu -->
    <section class="card" aria-labelledby="exp-t">
      <div class="row between">
        <h2 id="exp-t">Stock attendu <span class="muted count">{{ campaign.expected_count }}</span></h2>
        <button v-if="campaign.expected_count" type="button" class="btn-link" @click="listOpen = true">Voir la liste</button>
      </div>
      <div class="row" style="gap: 12px; align-items: stretch">
        <div v-for="g in byGarage" :key="g.id" class="gbox">
          <strong>{{ g.name }}</strong>
          <span class="big">{{ g.total }}</span>
          <span class="small muted">
            <template v-if="g.rows.length">{{ g.rows.map((r) => `${r.count} ${r.type}`).join(' · ') }}</template>
            <template v-else>Aucun véhicule attendu</template>
          </span>
        </div>
      </div>
      <p v-if="draft && !campaign.expected_count" class="small muted" style="margin: 0">
        Sans fichier, le stock attendu sera celui des véhicules connus des garages (types activés) à l'ouverture du comptage.
      </p>

      <template v-if="canManage && draft">
        <div class="row" style="gap: 10px; margin-top: 4px">
          <input ref="fileInput" type="file" accept=".csv,.txt,text/csv" hidden @change="upload" />
          <button type="button" class="btn btn-primary" :disabled="uploading" @click="fileInput?.click()">
            <span v-if="uploading" class="spinner" aria-hidden="true" />Importer un fichier de stock
          </button>
          <label class="lbl" style="flex-direction: row; align-items: center; gap: 8px">
            <span class="small muted">Type si le fichier ne le dit pas</span>
            <select v-model="forcedType" class="f f-sm" style="width: auto">
              <option value="">Automatique</option>
              <option v-for="t in ['VN', 'VO', 'VR', 'VD'] as VehicleType[]" :key="t" :value="t">{{ t }}</option>
            </select>
          </label>
        </div>
        <p class="small muted" style="margin: 0">Export « Déversement stock » d'Eris Motors (CSV, un fichier par type : VN, VO, VD…). Les colonnes de prix et de clients sont ignorées.</p>
      </template>

      <ul v-if="campaign.imports.length" class="imports">
        <li v-for="i in campaign.imports" :key="i.id">
          <span>{{ i.filename }}</span>
          <span class="small muted">
            {{ i.type ?? '' }} · {{ i.rows_count }} ligne(s) · stock au {{ fmtDate(i.stock_date) }} · {{ i.user }}
          </span>
          <span v-if="i.status === 'applied' && i.applied" class="small">{{ i.applied.created }} créé(s), {{ i.applied.updated }} mis à jour{{ i.applied.skipped ? `, ${i.applied.skipped} ignoré(s)` : '' }}</span>
          <span v-else-if="i.status === 'cancelled'" class="small muted">Annulé</span>
          <button v-else-if="i.status === 'preview' && canManage && draft" type="button" class="btn-link" @click="openPreview(i.id)">Reprendre</button>
        </li>
      </ul>
    </section>

    <!-- équipes -->
    <section class="card" aria-labelledby="tm-t">
      <div class="row between">
        <h2 id="tm-t">Équipes <span class="muted count">{{ campaign.teams.length }}</span></h2>
        <button v-if="canManage && !locked" type="button" class="btn" @click="openTeam('new')">Ajouter une équipe</button>
      </div>
      <p v-if="!campaign.teams.length" class="small muted" style="margin: 0">
        Composez les équipes (souvent des binômes) et donnez-leur leurs zones. Chacun voit ses zones dans l'appli le jour du comptage.
      </p>
      <div class="teams">
        <div v-for="t in campaign.teams" :key="t.id" class="team">
          <div class="row between">
            <strong>{{ t.name }}</strong>
            <span v-if="canManage && !locked" class="row" style="gap: 10px">
              <button type="button" class="btn-link" @click="openTeam(t)">Modifier</button>
              <button type="button" class="btn-link danger" @click="removeTeam(t)">Supprimer</button>
            </span>
          </div>
          <span class="small">{{ t.members.map((m) => m.name).join(', ') }}</span>
          <ul class="small muted" style="margin: 0; padding-left: 16px">
            <li v-for="a in t.assignments" :key="a.id">
              {{ a.garage }}{{ a.location ? ` · ${a.location}` : '' }}{{ a.zone ? ` · ${a.zone}` : '' }}{{ a.vehicle_types.length ? ` (${a.vehicle_types.join(', ')})` : '' }}
            </li>
            <li v-if="!t.assignments.length">Pas de zone attribuée : l'équipe choisit sur place.</li>
          </ul>
        </div>
      </div>
    </section>
  </div>

  <!-- aperçu de l'import -->
  <AppModal v-if="preview" :title="`Fichier ${preview.filename}`" wide @close="preview = null">
    <div class="col" style="gap: 14px">
      <div class="row" style="gap: 24px">
        <span><strong>{{ preview.rows_count }}</strong> véhicule(s)</span>
        <span v-if="preview.stock_date">Stock au <strong>{{ fmtDate(preview.stock_date) }}</strong></span>
        <span>{{ Object.entries(preview.by_type).map(([t, n]) => `${n} ${t}`).join(' · ') }}</span>
        <span class="muted">{{ preview.new }} nouveau(x), {{ preview.updated }} déjà connu(s)</span>
      </div>
      <div v-if="preview.locations.length" class="col" style="gap: 6px">
        <strong>À quel garage correspond chaque lieu du DMS ?</strong>
        <span class="small muted">Retenu pour les prochains imports.</span>
        <table class="t">
          <thead><tr><th>Lieu dans le fichier</th><th class="r">Véhicules</th><th>Garage</th><th>Lieu d'inventaire (facultatif)</th></tr></thead>
          <tbody>
            <tr v-for="l in preview.locations" :key="l.label">
              <td style="font-weight: 500">{{ l.label }}</td>
              <td class="r">{{ l.count }}</td>
              <td>
                <select v-model="mapping[l.label].garage_id" class="f f-sm" @change="mapping[l.label].location_id = null">
                  <option :value="null">Ignorer ces véhicules</option>
                  <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
              </td>
              <td>
                <select v-if="mapping[l.label].garage_id" v-model="mapping[l.label].location_id" class="f f-sm">
                  <option :value="null">Aucun</option>
                  <option v-for="loc in setup?.locations[mapping[l.label].garage_id!] ?? []" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                </select>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else-if="campaign.garages.length > 1" class="alert alert-warn" style="margin: 0">Le fichier n'a pas de colonne Lieu : les véhicules ne peuvent pas être répartis entre les garages.</p>
      <details v-if="preview.errors.length">
        <summary>{{ preview.errors.length }} remarque(s) sur le fichier</summary>
        <ul class="small"><li v-for="(e, i) in preview.errors.slice(0, 100)" :key="i">Ligne {{ e.line }} : {{ e.message }}</li></ul>
      </details>
      <details>
        <summary>Aperçu des premières lignes</summary>
        <table class="t small">
          <thead><tr><th>Type</th><th>VIN</th><th>Plaque</th><th>Véhicule</th><th>Lieu</th><th>Dossier</th></tr></thead>
          <tbody>
            <tr v-for="r in preview.sample" :key="r.line"><td>{{ r.type }}</td><td>{{ r.vin }}</td><td>{{ r.plate }}</td><td>{{ [r.make, r.model].filter(Boolean).join(' ') }}</td><td>{{ r.location }}</td><td>{{ r.dossier }}</td></tr>
          </tbody>
        </table>
      </details>
      <p v-if="preview.ignored_columns.length" class="small muted" style="margin: 0">Colonnes ignorées (non nécessaires à l'inventaire) : {{ preview.ignored_columns.join(', ') }}.</p>
    </div>
    <template #footer>
      <button type="button" class="btn btn-ghost" @click="cancelPreview">Annuler ce fichier</button>
      <span class="grow" />
      <button type="button" class="btn" @click="preview = null">Plus tard</button>
      <button type="button" class="btn btn-primary" :disabled="applying || preview.status !== 'preview'" @click="apply">
        <span v-if="applying" class="spinner" aria-hidden="true" />Importer {{ preview.rows_count }} véhicule(s)
      </button>
    </template>
  </AppModal>

  <!-- équipe -->
  <AppModal v-if="teamOpen" :title="teamOpen === 'new' ? 'Nouvelle équipe' : teamOpen.name" wide @close="teamOpen = null">
    <div class="col" style="gap: 14px">
      <label class="lbl" style="max-width: 320px">Nom<input v-model="teamForm.name" class="f" maxlength="80" /></label>
      <fieldset class="box">
        <legend>Membres</legend>
        <p v-if="!setup" class="small muted" style="margin: 0">Chargement…</p>
        <p v-else-if="!setup.people.length" class="small muted" style="margin: 0">Personne ne peut encore compter dans ces garages : créez une personne ci-dessous, ou donnez le droit « Compter dans un inventaire complet » dans Réglages, Équipe et droits.</p>
        <div v-if="setup?.people.length" class="people">
          <label v-for="p in setup?.people ?? []" :key="p.id" class="person" :class="{ on: teamForm.member_ids.includes(p.id) }">
            <input v-model="teamForm.member_ids" type="checkbox" :value="p.id" />
            <span class="person-txt">
              <span class="person-name">
                {{ p.name }}
                <span v-if="p.pending" class="cpill amber" title="Compte créé, mot de passe pas encore choisi">à activer</span>
              </span>
              <span class="person-meta">{{ p.role_label }} · {{ p.garage_ids.map(garageName).join(', ') }}</span>
            </span>
          </label>
        </div>
        <div v-if="personForm.open" class="inl">
          <div class="row" style="gap: 8px; flex-wrap: wrap; align-items: flex-end">
            <label class="lbl" style="flex: 2; min-width: 180px">Prénom et nom<input v-model="personForm.name" class="f f-sm" maxlength="120" @keydown.enter.prevent="createPerson" /></label>
            <label class="lbl" style="flex: 1; min-width: 150px">
              Rôle
              <select v-model="personForm.role" class="f f-sm">
                <option value="counter">Compteur</option>
                <option value="declarant">Responsable atelier / Rent</option>
              </select>
            </label>
            <label v-if="campaign.garages.length > 1" class="lbl" style="flex: 1; min-width: 150px">
              Garage
              <select v-model="personForm.garage_id" class="f f-sm">
                <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
              </select>
            </label>
            <label class="lbl" style="flex: 2; min-width: 180px">E-mail <span class="muted" style="font-weight: 400">(facultatif)</span><input v-model="personForm.email" type="email" class="f f-sm" maxlength="160" @keydown.enter.prevent="createPerson" /></label>
          </div>
          <span v-if="personForm.error" class="err">{{ personForm.error }}</span>
          <span class="small muted">Le compte est créé tout de suite. La personne choisit son mot de passe avec le lien d'activation (envoyé par e-mail si vous en indiquez un).</span>
          <div class="row" style="gap: 8px">
            <button type="button" class="btn btn-sm btn-primary" :disabled="personForm.busy" @click="createPerson"><span v-if="personForm.busy" class="spinner" aria-hidden="true" />Créer et ajouter</button>
            <button type="button" class="btn btn-sm" @click="personForm.open = false">Annuler</button>
          </div>
        </div>
        <button v-else-if="setup" type="button" class="btn-link" style="align-self: flex-start" @click="startPerson">+ Créer une personne</button>
        <div v-for="cr in created" :key="cr.link" class="alert alert-info small" style="padding: 8px 12px">
          Compte de <strong>{{ cr.name }}</strong> créé{{ cr.emailed ? ', lien envoyé par e-mail' : '' }}. Lien d'activation à lui transmettre :
          <button type="button" class="btn-link" style="min-height: 0" @click="copyLink(cr.link)">Copier le lien</button>
        </div>
      </fieldset>
      <fieldset class="box">
        <legend>Zones à compter</legend>
        <div v-for="(a, i) in teamForm.assignments" :key="i" class="row" style="gap: 8px; flex-wrap: nowrap">
          <select v-model="a.garage_id" class="f f-sm" style="max-width: 200px" @change="(a.location_id = null), (a.zone_id = null)">
            <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
          </select>
          <select class="f f-sm" :value="placeValue(a)" @change="setPlace(a, ($event.target as HTMLSelectElement).value)">
            <option v-for="o in placeOptions(a.garage_id)" :key="o.value" :value="o.value">{{ o.label }}</option>
          </select>
          <button type="button" class="btn-link danger" @click="teamForm.assignments.splice(i, 1)">Retirer</button>
        </div>
        <div v-if="placeForm.open" class="inl">
          <div class="row" style="gap: 8px; flex-wrap: wrap; align-items: flex-end">
            <label v-if="campaign.garages.length > 1" class="lbl" style="flex: 1; min-width: 150px">
              Garage
              <select v-model="placeForm.garage_id" class="f f-sm">
                <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
              </select>
            </label>
            <label class="lbl" style="flex: 1; min-width: 170px">Nom du lieu<input v-model="placeForm.name" class="f f-sm" maxlength="60" placeholder="Parking du haut" @keydown.enter.prevent="createPlace" /></label>
            <label class="lbl" style="flex: 2; min-width: 200px">Zones <span class="muted" style="font-weight: 400">(facultatif, séparées par des virgules)</span><input v-model="placeForm.zones" class="f f-sm" placeholder="Rangée A, Rangée B" @keydown.enter.prevent="createPlace" /></label>
          </div>
          <span v-if="placeForm.error" class="err">{{ placeForm.error }}</span>
          <span class="small muted">Pour réserver une zone à un type de véhicule, voyez ensuite Gestion de parc, Lieux et zones.</span>
          <div class="row" style="gap: 8px">
            <button type="button" class="btn btn-sm btn-primary" :disabled="placeForm.busy" @click="createPlace"><span v-if="placeForm.busy" class="spinner" aria-hidden="true" />Créer et ajouter</button>
            <button type="button" class="btn btn-sm" @click="placeForm.open = false">Annuler</button>
          </div>
        </div>
        <div class="row" style="gap: 12px">
          <button type="button" class="btn btn-sm" @click="addAssignment">Ajouter une zone</button>
          <button v-if="!placeForm.open && setup" type="button" class="btn-link" @click="startPlace">+ Créer un lieu</button>
        </div>
        <span class="small muted">Les membres doivent avoir accès au garage de chaque zone (page Groupe, accès aux autres garages).</span>
      </fieldset>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="teamOpen = null">Annuler</button>
      <button type="button" class="btn btn-primary" :disabled="teamBusy" @click="saveTeam"><span v-if="teamBusy" class="spinner" aria-hidden="true" />Enregistrer</button>
    </template>
  </AppModal>

  <AppModal v-if="listOpen" title="Stock attendu" wide @close="listOpen = false">
    <ExpectedList :campaign="campaign" />
    <template #footer><button type="button" class="btn" @click="listOpen = false">Fermer</button></template>
  </AppModal>
</template>

<style scoped>
.count {
  font-weight: 450;
}
.gbox {
  border: 1px solid #e3e3e3;
  border-radius: 10px;
  padding: 10px 14px;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 180px;
}
.big {
  font-size: 26px;
  font-weight: 650;
}
.imports {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.imports li {
  display: flex;
  gap: 10px;
  align-items: baseline;
  flex-wrap: wrap;
  border-top: 1px solid #f0f0f0;
  padding-top: 6px;
}
.teams {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 10px;
}
.team {
  border: 1px solid #e3e3e3;
  border-radius: 10px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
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
.inl {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px;
  border-radius: 8px;
  background: #f7f7f7;
}
.people {
  display: flex;
  flex-direction: column;
  max-height: 280px;
  overflow-y: auto;
  border: 1px solid #e3e3e3;
  border-radius: 8px;
}
.person {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 8px 12px;
  cursor: pointer;
  border-bottom: 1px solid #f0f0f0;
}
.person:last-child {
  border-bottom: 0;
}
.person:hover {
  background: #fafafa;
}
.person.on {
  background: #f3f6ff;
}
.person input {
  flex: none;
  width: 16px;
  height: 16px;
  margin: 0;
  accent-color: #303030;
}
.person-txt {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.person-name {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.3;
}
.person-name .cpill {
  font-size: 11px;
  padding: 1px 7px;
  white-space: nowrap;
}
.person-meta {
  font-size: 12px;
  color: #616161;
  line-height: 1.3;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
