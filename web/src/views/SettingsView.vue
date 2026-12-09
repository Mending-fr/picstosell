<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { del, get, patch, errorMessage } from '../api'
import { garageStatusLabel, monthName } from '../labels'
import { can, isManager, session, toast } from '../session'
import type { Garage, GarageRole, GarageSettings, Invitation, Perm, Usage, User } from '../types'
import { ROLE_LABEL, ROLE_HELP } from '../team'
import AppModal from '../components/AppModal.vue'
import LocationsPanel from '../components/LocationsPanel.vue'
import ActivityLog from '../components/ActivityLog.vue'
import InviteModal from '../components/InviteModal.vue'
import PendingInvitations from '../components/PendingInvitations.vue'
import MoreMenu, { type MenuItem } from '../components/MoreMenu.vue'

const route = useRoute()
const router = useRouter()
type Tab = 'team' | 'lieux' | 'journal' | 'photos' | 'docs' | 'plan'
const TABS = computed(() =>
  (
    [
      { id: 'team', label: 'Équipe et droits', show: can('settings.users') },
      { id: 'lieux', label: 'Lieux et zones', show: can('settings.locations', 'settings.group') },
      { id: 'journal', label: 'Journal', show: isManager.value },
      { id: 'photos', label: 'Photos', show: isManager.value },
      { id: 'docs', label: 'Documents', show: isManager.value },
      { id: 'plan', label: 'Abonnement et factures', show: isManager.value },
    ] as { id: Tab; label: string; show: boolean }[]
  ).filter((t) => t.show),
)
const tab = ref<Tab>((TABS.value.find((t) => t.id === route.query.onglet)?.id ?? TABS.value[0]?.id ?? 'team') as Tab)
function setTab(t: Tab) {
  tab.value = t
  router.replace({ query: { onglet: t } })
  if (t === 'plan' && !usage.value) loadUsage()
  if ((t === 'photos' || t === 'docs') && !garage.value) loadGarage()
}

// ---------- équipe ----------
const users = ref<User[] | null>(null)
const invitations = ref<Invitation[]>([])
const teamError = ref('')
const inviteOpen = ref(false)

async function loadUsers() {
  teamError.value = ''
  try {
    const r = await get<{ data: User[]; invitations: Invitation[]; roles: RoleDef[]; manageable: { key: Perm; label: string }[] }>('/users')
    users.value = r.data
    invitations.value = r.invitations
    roles.value = r.roles
    manageable.value = r.manageable
  } catch (e) {
    teamError.value = errorMessage(e)
  }
}
function onInvited(inv: Invitation) {
  invitations.value = [inv, ...invitations.value.filter((x) => x.id !== inv.id && (!inv.email || x.email !== inv.email))]
}

// ---------- rôle et droits ----------
// Chaque rôle donne des droits par défaut ; on peut en accorder ou en retirer à une personne. Tout est journalisé.
interface RoleDef { key: GarageRole; label: string; permissions: Perm[] }
const roles = ref<RoleDef[]>([])
const manageable = ref<{ key: Perm; label: string }[]>([])
const rightsOf = ref<User | null>(null)
const rightsForm = ref<{ role: GarageRole; perms: Perm[] }>({ role: 'photographer', perms: [] })
const rightsBusy = ref(false)
const roleDefaults = (r: GarageRole) => roles.value.find((x) => x.key === r)?.permissions ?? []
function openRights(u: User) {
  rightsOf.value = u
  rightsForm.value = { role: u.role as GarageRole, perms: [...(u.granted ?? [])] }
}
function onRoleChange() {
  rightsForm.value.perms = [...roleDefaults(rightsForm.value.role)]
}
async function saveRights() {
  const u = rightsOf.value
  if (!u) return
  const base = roleDefaults(rightsForm.value.role)
  const grant = rightsForm.value.perms.filter((p) => !base.includes(p))
  const revoke = base.filter((p) => !rightsForm.value.perms.includes(p) && manageable.value.some((m) => m.key === p))
  rightsBusy.value = true
  try {
    const body: Record<string, unknown> = { permissions: { grant, revoke } }
    if (rightsForm.value.role !== u.role) body.role = rightsForm.value.role
    const n = await patch<User>(`/users/${u.id}`, body)
    users.value = (users.value ?? []).map((x) => (x.id === u.id ? { ...x, ...n } : x))
    toast(`Droits de ${u.name} enregistrés.`)
    rightsOf.value = null
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    rightsBusy.value = false
  }
}

async function removeUser(u: User) {
  if (!window.confirm(`Retirer l'accès de ${u.name} ? Cette personne ne pourra plus se connecter.`)) return
  const before = users.value
  users.value = (users.value ?? []).filter((x) => x.id !== u.id)
  try {
    await del(`/users/${u.id}`)
    toast(`${u.name} n'a plus accès.`)
  } catch (e) {
    users.value = before
    toast(errorMessage(e), 'error')
  }
}

function userMenu(u: User): MenuItem[] {
  if (u.role === 'group_admin' || u.role === 'super_admin') return []
  return [
    { label: 'Rôle et droits', action: () => openRights(u) },
    { label: "Retirer l'accès", action: () => removeUser(u), danger: true },
  ]
}

// ---------- photos ----------
const garage = ref<Garage | null>(null)
async function loadGarage() {
  try {
    garage.value = await get<Garage>('/garage')
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}
async function setSetting<K extends keyof GarageSettings>(key: K, value: GarageSettings[K]) {
  if (!garage.value) return
  const before = garage.value.settings[key]
  garage.value.settings[key] = value
  try {
    const g = await patch<Garage>('/garage', { settings: { [key]: value } })
    garage.value = g
    session.garage = g
    toast('Réglage enregistré.')
  } catch (e) {
    garage.value.settings[key] = before
    toast(errorMessage(e), 'error')
  }
}

// ---------- abonnement ----------
const usage = ref<Usage | null>(null)
const usageError = ref('')
async function loadUsage() {
  usageError.value = ''
  try {
    usage.value = await get<Usage>('/usage')
  } catch (e) {
    usageError.value = errorMessage(e)
  }
}
const usagePct = computed(() => (usage.value && usage.value.quota ? Math.min(100, Math.round((usage.value.vehicles / usage.value.quota) * 100)) : 0))

onMounted(() => {
  if (can('settings.users')) loadUsers()
  if (tab.value === 'photos' || tab.value === 'docs') loadGarage()
  if (tab.value === 'plan') loadUsage()
})
</script>

<template>
  <h1>Réglages</h1>

  <div role="tablist" aria-label="Rubriques" class="tabs">
    <button v-for="t in TABS" :key="t.id" type="button" role="tab" class="tab" :aria-selected="tab === t.id" @click="setTab(t.id)">{{ t.label }}</button>
  </div>

  <!-- Équipe -->
  <template v-if="tab === 'team'">
    <p v-if="teamError" class="alert alert-error" role="alert">{{ teamError }} <button type="button" class="btn-link" @click="loadUsers">Réessayer</button></p>
    <section class="col" style="gap: 10px" aria-labelledby="mb-t">
      <div class="row between">
        <h2 id="mb-t">Membres <span v-if="users" class="muted" style="font-weight: 450">{{ users.length }}</span></h2>
        <button type="button" class="btn btn-primary" @click="inviteOpen = true">Inviter</button>
      </div>
      <div class="table-wrap">
        <table class="t">
          <thead>
            <tr><th>Nom</th><th>Rôle</th><th class="hide-s">Dernière connexion</th><th><span class="sr-only">Actions</span></th></tr>
          </thead>
          <tbody>
            <template v-if="!users && !teamError">
              <tr v-for="i in 2" :key="i"><td colspan="4"><span class="skel" style="display: block; width: 220px; height: 14px" /></td></tr>
            </template>
            <tr v-for="u in users ?? []" :key="u.id">
              <td>
                <span class="col" style="gap: 1px; min-width: 0">
                  <span style="font-weight: 500">{{ u.name }}{{ u.id === session.user?.id ? ' (vous)' : '' }}</span>
                  <span class="muted" style="font-size: 12px">{{ u.email }}</span>
                </span>
              </td>
              <td>
                {{ ROLE_LABEL[u.role] }}
                <span v-if="(u.permissions?.grant.length ?? 0) + (u.permissions?.revoke.length ?? 0)" class="small muted" title="Droits ajustés pour cette personne"> · droits ajustés</span>
              </td>
              <td class="soft hide-s">{{ u.invited ? 'Jamais connecté' : 'Déjà connecté' }}</td>
              <td style="text-align: right">
                <MoreMenu v-if="u.id !== session.user?.id && userMenu(u).length" :items="userMenu(u)" label="Gérer" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="invitations.length" class="col" style="gap: 10px" aria-labelledby="iv-t">
      <h2 id="iv-t">Invitations en attente</h2>
      <PendingInvitations :invitations="invitations" base="/invitations" @update="(l) => (invitations = l)" />
    </section>

    <InviteModal v-if="inviteOpen" @close="inviteOpen = false" @created="onInvited" />

    <AppModal v-if="rightsOf" :title="`Rôle et droits de ${rightsOf.name}`" @close="rightsOf = null">
      <div class="col" style="gap: 14px">
        <label class="lbl">
          Rôle
          <select v-model="rightsForm.role" class="f" @change="onRoleChange">
            <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.label }}</option>
          </select>
          <span class="hint">{{ ROLE_HELP[rightsForm.role] }}</span>
        </label>
        <fieldset class="perms">
          <legend>Droits</legend>
          <label v-for="m in manageable" :key="m.key" class="chk">
            <input v-model="rightsForm.perms" type="checkbox" :value="m.key" />
            {{ m.label }}
            <span v-if="roleDefaults(rightsForm.role).includes(m.key) !== rightsForm.perms.includes(m.key)" class="small" style="color: var(--amber-ink)">(ajusté)</span>
          </label>
        </fieldset>
        <p class="small muted" style="margin: 0">Un droit n'a d'effet que si l'activité est ouverte pour le garage (réglée par le groupe). Chaque changement est inscrit dans le journal.</p>
      </div>
      <template #footer>
        <button type="button" class="btn" @click="rightsOf = null">Annuler</button>
        <button type="button" class="btn btn-primary" :disabled="rightsBusy" @click="saveRights"><span v-if="rightsBusy" class="spinner" aria-hidden="true" />Enregistrer</button>
      </template>
    </AppModal>
  </template>

  <LocationsPanel v-if="tab === 'lieux'" />
  <ActivityLog v-if="tab === 'journal'" />

  <!-- Photos -->
  <section v-if="tab === 'photos'" class="card" aria-label="Photos">
    <template v-if="garage">
      <label class="check">
        <input type="checkbox" :checked="garage.settings.hide_plate" @change="setSetting('hide_plate', ($event.target as HTMLInputElement).checked)" />
        <span class="col" style="gap: 2px">
          <span style="font-weight: 500">Cacher la plaque sur les photos mises en ligne</span>
          <span class="muted" style="font-size: 13px">L'IA repère la plaque sur chaque photo publiée et la couvre d'une plaque à votre nom ou à votre logo. Vérifiez le résultat sur les premières photos.</span>
        </span>
      </label>
      <label class="check">
        <input type="checkbox" :checked="garage.settings.add_logo" @change="setSetting('add_logo', ($event.target as HTMLInputElement).checked)" />
        <span class="col" style="gap: 2px">
          <span style="font-weight: 500">Ajouter le logo du garage sur les photos</span>
          <span class="muted" style="font-size: 13px">Discret, en bas à droite. Le logo se change dans la page Site.</span>
        </span>
      </label>
      <label class="check">
        <input type="checkbox" :checked="garage.settings.review_before_publish" @change="setSetting('review_before_publish', ($event.target as HTMLInputElement).checked)" />
        <span class="col" style="gap: 2px">
          <span style="font-weight: 500">Vérifier chaque photo avant la mise en ligne</span>
          <span class="muted" style="font-size: 13px">Recommandé tant que vous découvrez l'outil.</span>
        </span>
      </label>
      <label class="lbl" style="max-width: 360px">
        Taille des photos téléchargées
        <select class="f" :value="garage.settings.export_size" @change="setSetting('export_size', ($event.target as HTMLSelectElement).value)">
          <option value="marketplace">Leboncoin et La Centrale (recommandé)</option>
          <option value="large">Grande taille</option>
        </select>
      </label>
    </template>
    <template v-else>
      <div v-for="i in 3" :key="i" class="skel" style="height: 52px" />
    </template>
  </section>

  <!-- Documents -->
  <section v-if="tab === 'docs'" class="card" aria-label="Documents">
    <template v-if="garage">
      <p class="muted" style="margin: 0; font-size: 13px">Ces informations apparaissent sur l'affiche prix, l'étiquette CO2 et la fiche offre. Ces documents s'impriment depuis la fiche de chaque voiture.</p>
      <div class="docs-grid">
        <label class="lbl">
          En-tête (en haut à gauche)
          <textarea class="f" rows="5" :value="garage.settings.doc_header ?? ''" :placeholder="`${garage.name.toUpperCase()}\nPrénom NOM\nAgent Renault\nAdresse\nCode postal VILLE`" @change="setSetting('doc_header', ($event.target as HTMLTextAreaElement).value.trim() || null)" />
          <span class="muted" style="font-weight: 400; font-size: 12px">Une ligne par information. La première s'écrit en gras. Le téléphone et le logo de la page Site sont ajoutés automatiquement.</span>
        </label>
        <div class="col" style="gap: 12px">
          <label class="lbl">Bandeau du bas<input class="f" :value="garage.settings.doc_footer ?? ''" placeholder="Ex. Renault Occasions" @change="setSetting('doc_footer', ($event.target as HTMLInputElement).value.trim() || null)" /></label>
          <label class="lbl">Mention sous le prix<input class="f" :value="garage.settings.price_note ?? ''" @change="setSetting('price_note', ($event.target as HTMLInputElement).value.trim() || null)" /></label>
          <label class="lbl">Garantie proposée par défaut<input class="f" :value="garage.settings.default_warranty ?? ''" placeholder="Ex. OR 12 mois" @change="setSetting('default_warranty', ($event.target as HTMLInputElement).value.trim() || null)" /></label>
          <label class="lbl">
            Couleur du titre
            <span class="row" style="gap: 8px; flex-wrap: nowrap">
              <input type="color" class="swatch-in" :value="garage.settings.doc_color ?? '#1b6d8f'" @change="setSetting('doc_color', ($event.target as HTMLInputElement).value)" />
              <span class="muted" style="font-weight: 400">{{ garage.settings.doc_color ?? '#1b6d8f' }}</span>
            </span>
          </label>
        </div>
      </div>
    </template>
    <template v-else>
      <div v-for="i in 3" :key="i" class="skel" style="height: 52px" />
    </template>
  </section>

  <!-- Abonnement -->
  <section v-if="tab === 'plan'" class="card" aria-label="Abonnement">
    <p v-if="usageError" class="alert alert-error" role="alert">{{ usageError }} <button type="button" class="btn-link" @click="loadUsage">Réessayer</button></p>
    <template v-if="usage">
      <div class="row between" style="align-items: flex-start">
        <div class="col" style="gap: 4px">
          <span class="muted" style="font-size: 13px">Votre abonnement</span>
          <span style="font-size: 24px; font-weight: 500">{{ usage.quota }} voitures par mois</span>
          <span style="font-size: 14px; color: var(--ink-2)">Photos, site, hébergement et assistance compris</span>
        </div>
        <span class="pill" style="background: #E9F5EE; color: #1E7A50">{{ session.garage ? garageStatusLabel(session.garage.status) : 'Actif' }}</span>
      </div>
      <div class="col" style="gap: 8px">
        <div class="row between" style="font-size: 15px">
          <span>Voitures en {{ monthName() }}</span><span style="font-weight: 500">{{ usage.vehicles }} sur {{ usage.quota }}</span>
        </div>
        <div class="bar" role="progressbar" :aria-valuenow="usagePct" aria-valuemin="0" aria-valuemax="100" aria-label="Voitures utilisées ce mois">
          <div :style="{ width: usagePct + '%', background: usagePct >= 100 ? '#A55A0B' : '#005BD3' }" />
        </div>
        <span class="muted" style="font-size: 13px">{{ usage.renders }} photo{{ usage.renders > 1 ? 's' : '' }} showroom préparée{{ usage.renders > 1 ? 's' : '' }} ce mois-ci.</span>
      </div>
      <div class="col">
        <span class="muted" style="font-size: 13px; font-weight: 500; padding-bottom: 6px">En plus ce mois-ci</span>
        <div v-for="(x, i) in usage.extras" :key="i" class="urow">
          <span>{{ x.label ?? 'Option' }}{{ x.quantity ? ` : ${x.quantity}` : '' }}</span>
          <span v-if="x.amount" style="font-weight: 500">{{ x.amount }} € HT</span>
        </div>
        <span v-if="!usage.extras.length" class="muted" style="font-size: 14px">Rien en plus ce mois-ci.</span>
      </div>
      <div class="col">
        <span class="muted" style="font-size: 13px; font-weight: 500; padding-bottom: 6px">Factures</span>
        <span class="muted" style="font-size: 14px">Vos factures apparaîtront ici. En attendant, l'équipe Mending vous les envoie par e-mail.</span>
      </div>
    </template>
    <template v-else-if="!usageError">
      <div v-for="i in 3" :key="i" class="skel" style="height: 40px" />
    </template>
  </section>
</template>

<style scoped>
.perms {
  border: 1px solid #e3e3e3;
  border-radius: 10px;
  padding: 10px 14px 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
}
.perms legend {
  font-weight: 600;
  font-size: 13px;
  padding: 0 4px;
}
.urow {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  padding: 14px 0;
  border-bottom: 1px solid var(--line-2);
  flex-wrap: wrap;
}
.docs-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
@media (max-width: 760px) {
  .docs-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
.swatch-in {
  width: 40px;
  height: 32px;
  border: 0;
  padding: 0;
  background: none;
  cursor: pointer;
}
.bar {
  height: 8px;
  background: #F1F3F6;
  border-radius: 4px;
}
.bar div {
  height: 8px;
  border-radius: 4px;
}
</style>
