<script setup lang="ts">
// Préparation d'un inventaire complet : stock attendu (import du fichier du DMS) et équipes avec leurs zones.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ApiError, del, get, post, put, errorMessage } from '../../api'
import { askConfirm } from '../../confirm'
import { session, toast } from '../../session'
import AppModal from '../AppModal.vue'
import ExpectedList from './ExpectedList.vue'
import PeoplePicker, { type Person } from './PeoplePicker.vue'
import type { Campaign, CampaignTeam, ImportPreview, InventoryLocation, VehicleType } from '../../types'

const props = defineProps<{ campaign: Campaign; canManage: boolean }>()
const emit = defineEmits<{ changed: []; coverage: [{ total: number; uncovered: number }] }>()

const draft = computed(() => props.campaign.status === 'draft')
const locked = computed(() => props.campaign.status === 'validated')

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
  if (
    unmappedCount.value &&
    !(await askConfirm({
      title: 'Importer sans ces véhicules ?',
      message: `${unmappedCount.value} véhicule(s) du fichier sont dans un lieu sans garage choisi : ils ne seront pas importés.`,
      confirm: 'Importer quand même',
    }))
  )
    return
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
  people: Person[]
  can_grant_access?: boolean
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
  placeForm.open = false
}
/** Personne créée depuis une fenêtre : elle rejoint la liste proposée. */
function personCreated(p: Person) {
  if (setup.value) setup.value.people = [...setup.value.people, p].sort((a, b) => a.name.localeCompare(b.name))
}
/** Accès ouvert à un garage : la personne est mise à jour dans la liste. */
function personUpdated(p: Person) {
  if (setup.value) setup.value.people = setup.value.people.map((x) => (x.id === p.id ? p : x))
}
const teamGarages = computed(() => [...new Set(teamForm.assignments.map((a) => a.garage_id))])

// ---------- créer un lieu sans quitter la fenêtre : ajouté aussitôt aux zones de l'équipe ----------
const placeForm = reactive({ open: false, garage_id: 0, name: '', zones: '', types: [] as VehicleType[], error: '', busy: false })
const allTypes = computed<VehicleType[]>(() => {
  const t = (session.context?.types ?? []).map((x) => x.key)
  return t.length ? t : ['VN', 'VO', 'VR', 'VD']
})
function startPlace() {
  Object.assign(placeForm, { open: true, garage_id: props.campaign.garages[0]?.id ?? 0, name: '', zones: '', types: [], error: '' })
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
    const loc = await post<InventoryLocation>(`/campaigns/${props.campaign.id}/locations`, { garage_id: placeForm.garage_id, name: placeForm.name.trim(), vehicle_types: placeForm.types, zones })
    if (setup.value) setup.value.locations = { ...setup.value.locations, [placeForm.garage_id]: [...(setup.value.locations[placeForm.garage_id] ?? []), loc] }
    teamForm.assignments.push({ garage_id: placeForm.garage_id, location_id: loc.id, zone_id: null })
    toast(`${loc.name} est créé et assigné à l'équipe.`)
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
    out.push({ value: `l${l.id}`, label: `${l.name} (lieu entier)${l.vehicle_types?.length ? ` (${l.vehicle_types.join(', ')})` : ''}` })
    for (const z of l.zones ?? []) {
      const t = z.effective_types ?? z.vehicle_types
      out.push({ value: `z${z.id}`, label: `${l.name} · ${z.name}${t.length ? ` (${t.join(', ')})` : ''}` })
    }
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
  if (!(await askConfirm({ title: `Supprimer ${t.name} ?`, message: 'Ses zones redeviennent sans équipe. Les comptages déjà faits sont conservés.', confirm: "Supprimer l'équipe", danger: true }))) return
  try {
    await del(`/campaigns/${props.campaign.id}/teams/${t.id}`)
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
// ---------- endroits à compter et qui les compte ----------
type Assignment = { garage_id: number; location_id: number | null; zone_id: number | null }
interface Spot extends Assignment {
  key: string
  garage: string
  label: string
  types: VehicleType[]
  teams: CampaignTeam[]
}
/** Chaque endroit à compter : les zones de chaque lieu, le lieu entier s'il n'a pas de zone, le garage s'il n'a pas de lieu. */
const spots = computed<Spot[]>(() => {
  if (!setup.value) return []
  const out: Spot[] = []
  for (const g of props.campaign.garages) {
    const covering = (zoneId: number | null, locId: number | null) =>
      props.campaign.teams.filter((t) =>
        t.assignments.some(
          (a) => a.garage_id === g.id && ((zoneId && a.zone_id === zoneId) || (!a.zone_id && locId && a.location_id === locId) || (!a.zone_id && !a.location_id)),
        ),
      )
    const locs = setup.value.locations[g.id] ?? []
    if (!locs.length) out.push({ key: `g${g.id}`, garage_id: g.id, location_id: null, zone_id: null, garage: g.name, label: 'Tout le garage', types: [], teams: covering(null, null) })
    for (const l of locs) {
      if (!l.zones?.length) {
        out.push({ key: `l${l.id}`, garage_id: g.id, location_id: l.id, zone_id: null, garage: g.name, label: l.name, types: l.vehicle_types ?? [], teams: covering(null, l.id) })
        continue
      }
      for (const z of l.zones)
        out.push({ key: `z${z.id}`, garage_id: g.id, location_id: null, zone_id: z.id, garage: g.name, label: `${l.name} · ${z.name}`, types: z.effective_types ?? z.vehicle_types, teams: covering(z.id, l.id) })
    }
  }
  return out
})
const uncovered = computed(() => spots.value.filter((s) => !s.teams.length).length)
watch([() => spots.value.length, uncovered], ([total, un]) => emit('coverage', { total, uncovered: un }), { immediate: true })
const onlyUncovered = ref(false)
const shownSpots = computed(() => (onlyUncovered.value ? spots.value.filter((s) => !s.teams.length) : spots.value))
const multiGarage = computed(() => props.campaign.garages.length > 1)
const spotGroups = computed(() =>
  props.campaign.garages.map((g) => ({ id: g.id, name: g.name, spots: shownSpots.value.filter((s) => s.garage_id === g.id) })).filter((g) => g.spots.length),
)

// Assigner un endroit : à une équipe existante, ou à une nouvelle équipe (personnes existantes ou nouveau compte).
const assignSpot = ref<Spot | null>(null)
const assignForm = reactive({ name: '', member_ids: [] as number[], busy: false })
function openAssign(sp: Spot) {
  assignSpot.value = sp
  assignForm.name = `Équipe ${props.campaign.teams.length + 1}`
  assignForm.member_ids = []
  if (!setup.value) loadSetup()
}
const toAssignment = (a: Assignment): Assignment => ({ garage_id: a.garage_id, location_id: a.zone_id ? null : a.location_id, zone_id: a.zone_id })
/** L'équipe a-t-elle cet endroit précis dans ses zones (et non le lieu entier ou tout le garage qui le contient) ? */
const sameSpot = (a: Assignment, sp: Assignment) =>
  a.garage_id === sp.garage_id && (sp.zone_id ? a.zone_id === sp.zone_id : !a.zone_id && (sp.location_id ? a.location_id === sp.location_id : !a.location_id))
const isDirect = (t: CampaignTeam, sp: Spot) => t.assignments.some((a) => sameSpot(a, sp))
/** Garde la fenêtre à jour après un changement : l'endroit ouvert est relu dans la liste recalculée. */
watch(spots, (list) => {
  if (assignSpot.value) assignSpot.value = list.find((x) => x.key === assignSpot.value!.key) ?? null
})
async function unassign(t: CampaignTeam) {
  const sp = assignSpot.value
  if (!sp) return
  assignForm.busy = true
  try {
    await put(`/campaigns/${props.campaign.id}/teams/${t.id}`, { name: t.name, member_ids: t.members.map((m) => m.id), assignments: t.assignments.filter((a) => !sameSpot(a, sp)).map(toAssignment) })
    toast(`${t.name} ne compte plus ${sp.label}.`)
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    assignForm.busy = false
  }
}
/** Membres d'une équipe sans accès au garage de l'endroit à assigner. */
function membersWithoutAccess(t: CampaignTeam): Person[] {
  const sp = assignSpot.value
  if (!sp || !setup.value) return []
  return t.members
    .map((m) => setup.value!.people.find((p) => p.id === m.id) ?? { id: m.id, name: m.name, role_label: '', garage_ids: [] })
    .filter((p) => !p.garage_ids.includes(sp.garage_id))
}
function teamGrantable(t: CampaignTeam): boolean {
  const sp = assignSpot.value
  return !!sp && !!setup.value?.can_grant_access && membersWithoutAccess(t).every((p) => (p.grantable_ids ?? []).includes(sp.garage_id))
}
async function assignToTeam(t: CampaignTeam) {
  const sp = assignSpot.value
  if (!sp) return
  const lacking = membersWithoutAccess(t)
  if (
    lacking.length &&
    !(await askConfirm({
      title: `Donner l'accès à ${sp.garage} ?`,
      message: `Pour assigner ${sp.label} à ${t.name}, ${lacking.length > 1 ? 'ces personnes doivent' : 'cette personne doit'} avoir accès au garage ${sp.garage} :`,
      subjects: lacking.map((p) => p.name),
      points: [
        `${lacking.length > 1 ? 'elles pourront' : 'elle pourra'} compter à ${sp.garage} dans cet inventaire et les suivants ;`,
        `${lacking.length > 1 ? 'elles verront' : 'elle verra'} le stock de ce garage dans l'application et sur le web ;`,
        "l'accès se retire ensuite dans la page Groupe.",
      ],
      confirm: "Donner l'accès et assigner",
    }))
  )
    return
  assignForm.busy = true
  try {
    for (const p of lacking) personUpdated(await post<Person>(`/campaigns/${props.campaign.id}/people/${p.id}/garages`, { garage_id: sp.garage_id }))
    await put(`/campaigns/${props.campaign.id}/teams/${t.id}`, {
      name: t.name,
      member_ids: t.members.map((m) => m.id),
      assignments: [...t.assignments.map(toAssignment), toAssignment(sp)],
    })
    toast(`${sp.label} est assigné à ${t.name}.`)
    assignSpot.value = null
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    assignForm.busy = false
  }
}
async function assignToNewTeam() {
  const sp = assignSpot.value
  if (!sp) return
  if (!assignForm.member_ids.length) return toast('Choisissez au moins une personne.', 'error')
  assignForm.busy = true
  try {
    await post(`/campaigns/${props.campaign.id}/teams`, { name: assignForm.name.trim() || 'Équipe', member_ids: assignForm.member_ids, assignments: [toAssignment(sp)] })
    toast(`${sp.label} est assigné à ${assignForm.name.trim() || 'la nouvelle équipe'}.`)
    assignSpot.value = null
    emit('changed')
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    assignForm.busy = false
  }
}
const otherTeams = computed(() => props.campaign.teams.filter((t) => !assignSpot.value?.teams.some((y) => y.id === t.id)))
const spotOf = (a: { garage: string | null; location: string | null; zone: string | null }) => [multiGarage.value ? a.garage : '', a.location, a.zone].filter(Boolean).join(' · ') || a.garage

const fmtDate = (d: string | null) => (d ? new Date(d).toLocaleDateString('fr-FR') : '–')
</script>

<template>
  <div class="col" style="gap: 12px">
    <!-- stock attendu -->
    <section class="card cp" aria-labelledby="exp-t">
      <div class="row between head">
        <div class="row" style="gap: 14px; flex-wrap: wrap; align-items: baseline">
          <h2 id="exp-t">Stock attendu <span class="muted count">{{ campaign.expected_count }}</span></h2>
          <span v-for="g in byGarage" :key="g.id" class="small">
            <strong v-if="multiGarage">{{ g.name }} {{ g.total }}</strong>
            <span class="muted">{{ multiGarage && g.rows.length ? ' · ' : '' }}{{ g.rows.length ? g.rows.map((r) => `${r.count} ${r.type}`).join(' · ') : multiGarage ? ' · aucun' : '' }}</span>
          </span>
          <button v-if="campaign.expected_count" type="button" class="btn-link small" @click="listOpen = true">Voir la liste</button>
        </div>
        <div v-if="canManage && draft" class="row" style="gap: 8px">
          <input ref="fileInput" type="file" accept=".csv,.txt,text/csv" hidden @change="upload" />
          <select v-model="forcedType" class="f f-sm" style="width: auto" aria-label="Type des véhicules du fichier" title="À choisir seulement si le fichier n'indique pas le type des véhicules">
            <option value="">Type lu dans le fichier</option>
            <option v-for="t in allTypes" :key="t" :value="t">Fichier de {{ t }} seulement</option>
          </select>
          <button type="button" class="btn btn-sm" :class="{ 'btn-primary': !campaign.expected_count }" :disabled="uploading" @click="fileInput?.click()">
            <span v-if="uploading" class="spinner" aria-hidden="true" />{{ campaign.expected_count ? 'Importer un autre fichier' : 'Importer le stock' }}
          </button>
        </div>
      </div>
      <p v-if="canManage && draft" class="small muted" style="margin: 0">
        <template v-if="!campaign.expected_count">Importez le fichier « Déversement stock » d'Eris Motors (CSV) : c'est la liste des véhicules à retrouver. Sans fichier, le stock attendu sera celui des véhicules déjà enregistrés dans PicsToSell.</template>
        <template v-else>Un fichier par type ou par site si besoin : chaque import complète le stock attendu.</template>
      </p>
      <details v-if="campaign.imports.length" class="imports">
        <summary class="small">{{ campaign.imports.length > 1 ? `${campaign.imports.length} fichiers importés` : '1 fichier importé' }}</summary>
        <ul>
          <li v-for="i in campaign.imports" :key="i.id">
            <span>{{ i.filename }}</span>
            <span class="small muted">{{ i.type ?? '' }} · {{ i.rows_count }} ligne(s) · stock au {{ fmtDate(i.stock_date) }} · {{ i.user }}</span>
            <span v-if="i.status === 'applied' && i.applied" class="small">{{ i.applied.created }} créé(s), {{ i.applied.updated }} mis à jour{{ i.applied.skipped ? `, ${i.applied.skipped} ignoré(s)` : '' }}</span>
            <span v-else-if="i.status === 'cancelled'" class="small muted">Annulé</span>
            <button v-else-if="i.status === 'preview' && canManage && draft" type="button" class="btn-link" @click="openPreview(i.id)">Terminer l'import</button>
          </li>
        </ul>
      </details>
    </section>

    <!-- qui compte quoi -->
    <section v-if="canManage" class="card cp" aria-labelledby="sp-t">
      <div class="row between head">
        <div class="row" style="gap: 12px; align-items: baseline">
          <h2 id="sp-t">Zones à compter <span class="muted count">{{ spots.length }}</span></h2>
          <span v-if="setup && spots.length" class="small" :class="uncovered ? 'warn' : 'ok'">{{ uncovered ? `${uncovered} sans équipe` : 'Chaque zone a une équipe' }}</span>
        </div>
        <label v-if="uncovered && uncovered < spots.length" class="chk small"><input v-model="onlyUncovered" type="checkbox" /> Afficher seulement les zones sans équipe</label>
      </div>
      <p v-if="!setup" class="small muted" style="margin: 0">Chargement…</p>
      <table v-else class="spots">
        <tbody v-for="grp in spotGroups" :key="grp.id">
          <tr v-if="multiGarage" class="grp"><td colspan="3">{{ grp.name }}</td></tr>
          <tr v-for="sp in grp.spots" :key="sp.key" :class="{ free: !sp.teams.length }">
            <td class="sp-where">
              {{ sp.label }}
              <span v-for="t in sp.types" :key="t" class="vt">{{ t }}</span>
            </td>
            <td class="sp-who">
              <template v-if="sp.teams.length">
                <span v-for="t in sp.teams" :key="t.id" class="who"><strong>{{ t.name }}</strong> <span class="muted">{{ t.members.map((m) => m.name).join(', ') }}</span></span>
              </template>
              <span v-else class="cpill amber">Aucune équipe</span>
            </td>
            <td class="sp-act">
              <button v-if="!locked" type="button" class="btn btn-sm" :class="{ 'btn-primary': !sp.teams.length }" @click="openAssign(sp)">{{ sp.teams.length ? 'Modifier' : 'Assigner une équipe' }}</button>
            </td>
          </tr>
        </tbody>
      </table>
      <p class="small muted" style="margin: 0">Il manque un lieu ou une zone ? <RouterLink to="/parc/lieux">Gérer les lieux et zones</RouterLink></p>
    </section>

    <!-- équipes -->
    <section class="card cp" aria-labelledby="tm-t">
      <div class="row between head">
        <h2 id="tm-t">Équipes <span class="muted count">{{ campaign.teams.length }}</span></h2>
        <button v-if="canManage && !locked" type="button" class="btn btn-sm" @click="openTeam('new')">Créer une équipe</button>
      </div>
      <p v-if="!campaign.teams.length" class="small muted" style="margin: 0">
        Une équipe, c'est une ou plusieurs personnes qui comptent ensemble (souvent un binôme). Le jour du comptage, chacun retrouve ses zones dans l'application.
      </p>
      <table v-else class="spots">
        <tbody>
          <tr v-for="t in campaign.teams" :key="t.id">
            <td class="tm-name"><strong>{{ t.name }}</strong></td>
            <td>{{ t.members.map((m) => m.name).join(', ') }}</td>
            <td class="small muted">
              <template v-if="t.assignments.length">{{ t.assignments.map(spotOf).join(' ; ') }}</template>
              <template v-else>Aucune zone assignée : compte tout le garage</template>
            </td>
            <td v-if="canManage && !locked" class="sp-act">
              <button type="button" class="btn-link" @click="openTeam(t)">Modifier</button>
              <button type="button" class="btn-link danger" style="margin-left: 10px" @click="removeTeam(t)">Supprimer</button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>

  <!-- aperçu de l'import -->
  <AppModal v-if="preview" :title="`Importer ${preview.filename}`" wide @close="preview = null">
    <div class="col" style="gap: 14px">
      <div class="row" style="gap: 24px">
        <span><strong>{{ preview.rows_count }}</strong> véhicule(s)</span>
        <span v-if="preview.stock_date">Stock au <strong>{{ fmtDate(preview.stock_date) }}</strong></span>
        <span>{{ Object.entries(preview.by_type).map(([t, n]) => `${n} ${t}`).join(' · ') }}</span>
        <span class="muted">{{ preview.new }} nouveau(x) dans PicsToSell, {{ preview.updated }} déjà enregistré(s)</span>
      </div>
      <div v-if="preview.locations.length" class="col" style="gap: 6px">
        <strong>À quel garage correspond chaque lieu du fichier ?</strong>
        <span class="small muted">Votre choix est retenu pour les prochains imports.</span>
        <table class="t">
          <thead><tr><th>Lieu dans le fichier</th><th class="r">Véhicules</th><th>Garage</th><th>Lieu dans PicsToSell (facultatif)</th></tr></thead>
          <tbody>
            <tr v-for="l in preview.locations" :key="l.label">
              <td style="font-weight: 500">{{ l.label }}</td>
              <td class="r">{{ l.count }}</td>
              <td>
                <select v-model="mapping[l.label].garage_id" class="f f-sm" @change="mapping[l.label].location_id = null">
                  <option :value="null">Ne pas importer ces véhicules</option>
                  <option v-for="g in campaign.garages" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
              </td>
              <td>
                <select v-if="mapping[l.label].garage_id" v-model="mapping[l.label].location_id" class="f f-sm">
                  <option :value="null">Sans lieu précis</option>
                  <option v-for="loc in setup?.locations[mapping[l.label].garage_id!] ?? []" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                </select>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else-if="campaign.garages.length > 1" class="alert alert-warn" style="margin: 0">Le fichier n'a pas de colonne Lieu : les véhicules ne peuvent pas être répartis entre les garages.</p>
      <details v-if="preview.errors.length">
        <summary>{{ preview.errors.length }} ligne(s) du fichier à vérifier</summary>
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
      <button type="button" class="btn btn-ghost" @click="cancelPreview">Abandonner ce fichier</button>
      <span class="grow" />
      <button type="button" class="btn" @click="preview = null">Terminer plus tard</button>
      <button type="button" class="btn btn-primary" :disabled="applying || preview.status !== 'preview'" @click="apply">
        <span v-if="applying" class="spinner" aria-hidden="true" />Importer {{ preview.rows_count }} véhicule(s)
      </button>
    </template>
  </AppModal>

  <!-- équipe -->
  <AppModal v-if="teamOpen" :title="teamOpen === 'new' ? 'Créer une équipe' : `Modifier ${teamOpen.name}`" wide @close="teamOpen = null">
    <div class="col" style="gap: 14px">
      <label class="lbl" style="max-width: 320px">Nom de l'équipe<input v-model="teamForm.name" class="f" maxlength="80" /></label>
      <fieldset class="box">
        <legend>Membres</legend>
        <PeoplePicker v-model="teamForm.member_ids" :people="setup?.people ?? null" :campaign-id="campaign.id" :garages="campaign.garages" :need-garages="teamGarages" :can-grant="setup?.can_grant_access" @created="personCreated" @updated="personUpdated" />
      </fieldset>
      <fieldset class="box">
        <legend>Zones à compter</legend>
        <span v-if="!teamForm.assignments.length" class="small muted">Aucune zone assignée : l'équipe compte tout le garage.</span>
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
          <div class="row" style="gap: 10px; flex-wrap: wrap">
            <span class="small" style="font-weight: 500">Types acceptés</span>
            <label v-for="t in allTypes" :key="t" class="chk small"><input v-model="placeForm.types" type="checkbox" :value="t" /> {{ t }}</label>
            <span class="small muted">{{ placeForm.types.length ? 'seulement (repris par ses zones)' : 'tous les types' }}</span>
          </div>
          <span v-if="placeForm.error" class="err">{{ placeForm.error }}</span>
          <span class="small muted">Pour réserver une zone précise à un type, allez ensuite dans Lieux et zones.</span>
          <div class="row" style="gap: 8px">
            <button type="button" class="btn btn-sm btn-primary" :disabled="placeForm.busy" @click="createPlace"><span v-if="placeForm.busy" class="spinner" aria-hidden="true" />Créer le lieu et l'assigner</button>
            <button type="button" class="btn btn-sm" @click="placeForm.open = false">Annuler</button>
          </div>
        </div>
        <div class="row" style="gap: 12px">
          <button type="button" class="btn btn-sm" @click="addAssignment">Assigner une zone</button>
          <button v-if="!placeForm.open && setup" type="button" class="btn-link" @click="startPlace">Créer un lieu</button>
        </div>
      </fieldset>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="teamOpen = null">Annuler</button>
      <button type="button" class="btn btn-primary" :disabled="teamBusy" @click="saveTeam"><span v-if="teamBusy" class="spinner" aria-hidden="true" />{{ teamOpen === 'new' ? "Créer l'équipe" : 'Enregistrer' }}</button>
    </template>
  </AppModal>

  <!-- qui compte cet endroit -->
  <AppModal v-if="assignSpot" :title="`Qui compte ${assignSpot.label} ?`" wide @close="assignSpot = null">
    <div class="col" style="gap: 14px">
      <p v-if="multiGarage" class="small muted" style="margin: 0">{{ assignSpot.garage }}</p>
      <fieldset v-if="assignSpot.teams.length" class="box">
        <legend>{{ assignSpot.teams.length > 1 ? 'Équipes assignées' : 'Équipe assignée' }}</legend>
        <div class="teams-pick">
          <div v-for="t in assignSpot.teams" :key="t.id" class="tpick">
            <span class="person-txt">
              <strong>{{ t.name }}</strong>
              <span class="small muted">{{ t.members.map((m) => m.name).join(', ') }}</span>
            </span>
            <button v-if="isDirect(t, assignSpot)" type="button" class="btn btn-sm" :disabled="assignForm.busy" @click="unassign(t)">Retirer</button>
            <span v-else class="small muted" style="text-align: right">
              Compte {{ assignSpot.zone_id ? 'tout le lieu' : 'tout le garage' }}
              <button type="button" class="btn-link" style="margin-left: 6px" @click="(assignSpot = null), openTeam(t)">Modifier l'équipe</button>
            </span>
          </div>
        </div>
      </fieldset>
      <fieldset v-if="otherTeams.length" class="box">
        <legend>Assigner à une équipe existante</legend>
        <div class="teams-pick">
          <div v-for="t in otherTeams" :key="t.id" class="tpick">
            <span class="person-txt">
              <strong>{{ t.name }}</strong>
              <span class="small muted">{{ t.members.map((m) => m.name).join(', ') }}<template v-if="t.assignments.length"> · {{ t.assignments.length > 1 ? `${t.assignments.length} zones` : '1 zone' }}</template></span>
              <span v-if="membersWithoutAccess(t).length" class="small noacc">{{ membersWithoutAccess(t).map((p) => p.name).join(', ') }} n'{{ membersWithoutAccess(t).length > 1 ? 'ont' : 'a' }} pas accès à {{ assignSpot!.garage }}</span>
            </span>
            <button v-if="!membersWithoutAccess(t).length" type="button" class="btn btn-sm" :disabled="assignForm.busy" @click="assignToTeam(t)">Assigner</button>
            <button v-else-if="teamGrantable(t)" type="button" class="btn btn-sm" :disabled="assignForm.busy" @click="assignToTeam(t)">Donner l'accès et assigner</button>
            <span v-else class="small muted" style="text-align: right; max-width: 200px">Accès à demander à l'administrateur du groupe</span>
          </div>
        </div>
      </fieldset>
      <fieldset class="box">
        <legend>Assigner à une nouvelle équipe</legend>
        <label class="lbl" style="max-width: 280px">Nom de l'équipe<input v-model="assignForm.name" class="f f-sm" maxlength="80" /></label>
        <span class="small" style="font-weight: 500">Membres</span>
        <PeoplePicker v-model="assignForm.member_ids" :people="setup?.people ?? null" :campaign-id="campaign.id" :garages="campaign.garages" :need-garages="[assignSpot.garage_id]" :can-grant="setup?.can_grant_access" @created="personCreated" @updated="personUpdated" />
        <button type="button" class="btn btn-sm btn-primary" style="align-self: flex-start" :disabled="assignForm.busy || !assignForm.member_ids.length" @click="assignToNewTeam">
          <span v-if="assignForm.busy" class="spinner" aria-hidden="true" />Créer l'équipe et l'assigner
        </button>
      </fieldset>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="assignSpot = null">Fermer</button>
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
.imports ul {
  list-style: none;
  margin: 6px 0 0;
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
.cp {
  gap: 8px;
  padding-top: 14px;
  padding-bottom: 14px;
}
.cp h2 {
  margin: 0;
  font-size: 16px;
}
.head {
  gap: 10px;
  flex-wrap: wrap;
}
.warn {
  color: #8a5300;
  font-weight: 600;
}
.ok {
  color: #1e7a50;
}
.spots {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;
}
.spots td {
  padding: 6px 8px;
  border-top: 1px solid #f0f0f0;
  vertical-align: middle;
}
.spots td:first-child {
  padding-left: 0;
}
.spots tr.grp td {
  padding: 10px 0 4px;
  border-top: 0;
  font-size: 12px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: #616161;
}
.spots tr.free td {
  background: #fffaf0;
}
.sp-where {
  font-weight: 500;
  white-space: nowrap;
}
.sp-where .vt {
  margin-left: 6px;
}
.sp-who {
  width: 100%;
}
.who {
  display: inline-block;
  margin-right: 14px;
}
.sp-act {
  text-align: right;
  white-space: nowrap;
  padding-right: 0 !important;
}
.tm-name {
  white-space: nowrap;
}
.teams-pick {
  display: flex;
  flex-direction: column;
  border: 1px solid #e3e3e3;
  border-radius: 8px;
}
.tpick {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 7px 12px;
  border-bottom: 1px solid #f0f0f0;
}
.tpick:last-child {
  border-bottom: 0;
}
.noacc {
  color: #8a5300;
}
.person-txt {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
</style>
