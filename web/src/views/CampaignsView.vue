<script setup lang="ts">
// Inventaires complets : la liste et la création. Un inventaire peut couvrir plusieurs garages du groupe.
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, get, post, errorMessage } from '../api'
import { can, session, toast } from '../session'
import AppModal from '../components/AppModal.vue'
import type { Campaign, CampaignStatus, CampaignSummary } from '../types'

const route = useRoute()
const router = useRouter()
const list = ref<CampaignSummary[] | null>(null)
const error = ref('')

async function load() {
  error.value = ''
  try {
    list.value = (await get<{ data: CampaignSummary[] }>('/campaigns')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const PILL: Record<CampaignStatus, string> = { draft: 'grey', counting: 'blue', validating: 'amber', validated: 'green' }
const day = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }) : '–')

// ---------- création ----------
const creating = ref(false)
const form = reactive({ name: '', scheduled_on: '', garage_ids: [] as number[] })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
const currentId = computed(() => session.garageId)
/** Garages du même groupe auxquels la personne a accès. */
const sameGroup = computed(() => {
  const gid = session.context?.garage.group_id
  return gid ? session.garages : session.garages.filter((g) => g.id === currentId.value)
})
function openCreate() {
  const d = new Date()
  form.name = `Inventaire ${d.toLocaleDateString('fr-FR', { month: 'long', year: 'numeric' })}`
  form.scheduled_on = ''
  form.garage_ids = currentId.value ? [currentId.value] : []
  errors.value = {}
  creating.value = true
}
onMounted(() => {
  load()
  // Depuis l'accueil (« Planifier un inventaire ») : la création s'ouvre directement.
  if (route.query.nouveau && can('inventory.full.manage')) {
    router.replace({ query: {} })
    openCreate()
  }
})
async function create() {
  errors.value = {}
  if (!form.name.trim()) errors.value.name = "Donnez un nom à l'inventaire."
  if (!form.garage_ids.length) errors.value.garage_ids = 'Choisissez au moins un garage.'
  if (Object.keys(errors.value).length) return
  busy.value = true
  try {
    const c = await post<Campaign>('/campaigns', { name: form.name.trim(), scheduled_on: form.scheduled_on || null, garage_ids: form.garage_ids })
    toast('Inventaire créé. Préparez-le, puis ouvrez le comptage.')
    router.push(`/inventaires/${c.id}`)
  } catch (e) {
    if (e instanceof ApiError && e.status === 422 && Object.keys(e.errors).length) for (const [k, m] of Object.entries(e.errors)) errors.value[k.split('.')[0]] = m[0]
    else toast(errorMessage(e), 'error')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="page">
    <div class="page-head">
      <h1>Inventaires complets</h1>
      <button v-if="can('inventory.full.manage')" type="button" class="btn btn-primary" @click="openCreate">Créer un inventaire</button>
    </div>
    <p class="muted" style="margin-top: 0">
      Un inventaire complet se fait en trois étapes : la préparation (stock attendu, zones et équipes), le comptage par les équipes dans l'application, puis la validation des anomalies et le procès-verbal.
    </p>
    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>

    <div class="table-wrap">
      <table class="t">
        <thead>
          <tr><th>Inventaire</th><th>Étape</th><th>Garages</th><th>Date prévue</th><th class="r">Véhicules attendus</th><th class="r">Anomalies</th></tr>
        </thead>
        <tbody>
          <tr v-if="!list && !error"><td colspan="6"><span class="skel" style="display: block; width: 240px; height: 14px" /></td></tr>
          <tr v-for="c in list ?? []" :key="c.id" class="clickable" @click="router.push(`/inventaires/${c.id}`)">
            <td><RouterLink :to="`/inventaires/${c.id}`" class="car-link" @click.stop>{{ c.name }}</RouterLink></td>
            <td><span class="cpill" :class="PILL[c.status]">{{ c.status_label }}</span><span v-if="c.with_reserves" class="small muted"> avec réserves</span></td>
            <td class="soft">{{ c.garages.map((g) => g.name).join(', ') }}</td>
            <td class="soft">{{ day(c.scheduled_on) }}</td>
            <td class="r">{{ c.expected_count || '–' }}</td>
            <td class="r">
              {{ c.status === 'draft' || c.status === 'counting' ? '–' : c.anomalies_count }}
              <span v-if="c.unresolved_count" class="small" style="color: var(--amber-ink)"> ({{ c.unresolved_count }} à signaler)</span>
            </td>
          </tr>
          <tr v-if="list && !list.length"><td colspan="6" class="muted">Aucun inventaire complet pour l'instant.<template v-if="can('inventory.full.manage')"> Créez le premier avec le bouton « Créer un inventaire ».</template></td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <AppModal v-if="creating" title="Créer un inventaire complet" @close="creating = false">
    <form id="new-c" class="col" style="gap: 14px" @submit.prevent="create">
      <label class="lbl">
        Nom de l'inventaire
        <input v-model="form.name" class="f" maxlength="120" :aria-invalid="!!errors.name" />
        <span v-if="errors.name" class="err">{{ errors.name }}</span>
      </label>
      <label class="lbl" style="max-width: 220px">
        Date prévue <span class="muted" style="font-weight: 400">(facultatif)</span>
        <input v-model="form.scheduled_on" class="f" type="date" />
      </label>
      <fieldset v-if="sameGroup.length > 1" class="box">
        <legend>Garages à inventorier</legend>
        <label v-for="g in sameGroup" :key="g.id" class="chk">
          <input v-model="form.garage_ids" type="checkbox" :value="g.id" :disabled="g.id === currentId" />
          {{ g.name }}<span v-if="g.id === currentId" class="small muted"> (garage courant)</span>
        </label>
        <span class="small muted">Un véhicule compté dans un autre garage que le sien est repéré automatiquement.</span>
        <span v-if="errors.garage_ids" class="err">{{ errors.garage_ids }}</span>
      </fieldset>
    </form>
    <template #footer>
      <button type="button" class="btn" @click="creating = false">Annuler</button>
      <button type="submit" form="new-c" class="btn btn-primary" :disabled="busy"><span v-if="busy" class="spinner" aria-hidden="true" />Créer l'inventaire</button>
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
