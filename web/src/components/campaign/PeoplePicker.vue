<script setup lang="ts">
// Choix des membres d'une équipe, avec création d'un compte sur place (compte immédiat, lien d'activation).
import { computed, reactive, ref } from 'vue'
import { ApiError, post, errorMessage } from '../../api'
import { askConfirm } from '../../confirm'
import { toast } from '../../session'

export interface Person {
  id: number
  name: string
  role_label: string
  /** Garages de l'inventaire où elle peut compter. */
  garage_ids: number[]
  /** Garages du groupe où elle pourrait compter si on lui en ouvrait l'accès. */
  grantable_ids?: number[]
  pending?: boolean
}

const props = defineProps<{
  people: Person[] | null
  campaignId: number
  garages: { id: number; name: string }[]
  /** Garages où l'équipe doit compter : une personne sans accès à l'un d'eux est grisée. */
  needGarages?: number[]
  /** L'utilisateur peut ouvrir l'accès à un garage (administrateur du groupe). */
  canGrant?: boolean
}>()
const model = defineModel<number[]>({ required: true })
const emit = defineEmits<{ created: [person: Person]; updated: [person: Person] }>()

/** Garages requis auxquels la personne n'a pas accès. */
const missing = (p: Person) => (props.needGarages ?? []).filter((g) => !p.garage_ids.includes(g))
const grantable = (p: Person) => {
  const m = missing(p)
  return !!props.canGrant && m.length > 0 && m.every((g) => (p.grantable_ids ?? []).includes(g))
}
/** Les personnes qui ont accès d'abord, les autres en dessous. */
const sorted = computed(() => [...(props.people ?? [])].sort((a, b) => Number(missing(a).length > 0) - Number(missing(b).length > 0)))
const granting = ref<number | null>(null)
async function grant(p: Person) {
  const m = missing(p)
  const names = m.map(garageName).join(', ')
  const ok = await askConfirm({
    title: `Donner l'accès à ${names} ?`,
    message: `${p.name} n'a pas encore accès à ce garage. En lui donnant l'accès :`,
    points: [
      `cette personne pourra compter à ${names} dans cet inventaire et les suivants ;`,
      'elle verra le stock de ce garage dans l\'application et sur le web ;',
      'l\'accès se retire ensuite dans la page Groupe.',
    ],
    confirm: "Donner l'accès",
  })
  if (!ok) return
  granting.value = p.id
  try {
    let updated = p
    for (const g of m) updated = await post<Person>(`/campaigns/${props.campaignId}/people/${p.id}/garages`, { garage_id: g })
    emit('updated', updated)
    if (!model.value.includes(p.id)) model.value = [...model.value, p.id]
    toast(`${p.name} a maintenant accès à ${names}.`)
  } catch (e) {
    toast(errorMessage(e), 'error')
  } finally {
    granting.value = null
  }
}

const garageName = (id: number) => props.garages.find((g) => g.id === id)?.name ?? `Garage ${id}`

const form = reactive({ open: false, name: '', role: 'counter' as 'counter' | 'declarant', garage_id: 0, email: '', error: '', busy: false })
/** Comptes créés ici, avec leur lien d'activation à transmettre. */
const created = ref<{ name: string; link: string; emailed: boolean }[]>([])

function start() {
  Object.assign(form, { open: true, name: '', role: 'counter', garage_id: props.garages[0]?.id ?? 0, email: '', error: '' })
}
async function create() {
  form.error = ''
  if (!form.name.trim()) {
    form.error = 'Indiquez le prénom et le nom.'
    return
  }
  form.busy = true
  try {
    const r = await post<{ person: Person; invitation: { link: string; email: string | null } }>(`/campaigns/${props.campaignId}/people`, {
      name: form.name.trim(),
      role: form.role,
      garage_id: form.garage_id,
      email: form.email.trim() || null,
    })
    emit('created', r.person)
    if (!model.value.includes(r.person.id)) model.value = [...model.value, r.person.id]
    created.value.push({ name: r.person.name, link: r.invitation.link, emailed: !!r.invitation.email })
    form.open = false
  } catch (e) {
    form.error = e instanceof ApiError && e.status === 422 && Object.keys(e.errors).length ? Object.values(e.errors)[0][0] : errorMessage(e)
  } finally {
    form.busy = false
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
</script>

<template>
  <div class="col" style="gap: 8px">
    <p v-if="!people" class="small muted" style="margin: 0">Chargement…</p>
    <p v-else-if="!people.length" class="small muted" style="margin: 0">
      Personne ne peut encore compter dans ces garages. Créez une personne ci-dessous, ou donnez le droit « Compter dans un inventaire complet » dans Réglages, Équipe et droits.
    </p>
    <div v-if="people?.length" class="people">
      <label v-for="p in sorted" :key="p.id" class="person" :class="{ on: model.includes(p.id), off: missing(p).length }">
        <input v-model="model" type="checkbox" :value="p.id" :disabled="missing(p).length > 0 && !model.includes(p.id)" />
        <span class="person-txt">
          <span class="person-name">
            {{ p.name }}
            <span v-if="p.pending" class="cpill amber" title="Compte créé, mot de passe pas encore choisi">à activer</span>
          </span>
          <span class="person-meta">
            {{ p.role_label }} · {{ p.garage_ids.map(garageName).join(', ') }}
            <span v-if="missing(p).length" class="noacc"> · n'a pas accès à {{ missing(p).map(garageName).join(', ') }}</span>
          </span>
        </span>
        <button v-if="grantable(p)" type="button" class="btn btn-sm grant" :disabled="granting === p.id" @click.prevent="grant(p)">
          <span v-if="granting === p.id" class="spinner" aria-hidden="true" />Donner l'accès
        </button>
        <span v-else-if="missing(p).length" class="small muted grant" title="Seul l'administrateur du groupe peut ouvrir l'accès à un garage">Accès à demander à l'administrateur du groupe</span>
      </label>
    </div>
    <div v-if="form.open" class="inl">
      <div class="row" style="gap: 8px; flex-wrap: wrap; align-items: flex-end">
        <label class="lbl" style="flex: 2; min-width: 180px">Prénom et nom<input v-model="form.name" class="f f-sm" maxlength="120" @keydown.enter.prevent="create" /></label>
        <label class="lbl" style="flex: 1; min-width: 150px">
          Rôle
          <select v-model="form.role" class="f f-sm">
            <option value="counter">Compteur</option>
            <option value="declarant">Responsable atelier / Rent</option>
          </select>
        </label>
        <label v-if="garages.length > 1" class="lbl" style="flex: 1; min-width: 150px">
          Garage
          <select v-model="form.garage_id" class="f f-sm">
            <option v-for="g in garages" :key="g.id" :value="g.id">{{ g.name }}</option>
          </select>
        </label>
        <label class="lbl" style="flex: 2; min-width: 180px">E-mail <span class="muted" style="font-weight: 400">(facultatif)</span><input v-model="form.email" type="email" class="f f-sm" maxlength="160" @keydown.enter.prevent="create" /></label>
      </div>
      <span v-if="form.error" class="err">{{ form.error }}</span>
      <span class="small muted">Le compte est créé tout de suite. La personne choisit son mot de passe avec le lien d'activation (envoyé par e-mail si vous en indiquez un).</span>
      <div class="row" style="gap: 8px">
        <button type="button" class="btn btn-sm btn-primary" :disabled="form.busy" @click="create"><span v-if="form.busy" class="spinner" aria-hidden="true" />Créer la personne et l'ajouter</button>
        <button type="button" class="btn btn-sm" @click="form.open = false">Annuler</button>
      </div>
    </div>
    <button v-else-if="people" type="button" class="btn-link" style="align-self: flex-start" @click="start">Créer une personne</button>
    <div v-for="cr in created" :key="cr.link" class="alert alert-info small" style="padding: 8px 12px; margin: 0">
      Compte de <strong>{{ cr.name }}</strong> créé{{ cr.emailed ? ', lien envoyé par e-mail' : '' }}. Lien d'activation à lui transmettre :
      <button type="button" class="btn-link" style="min-height: 0" @click="copyLink(cr.link)">Copier le lien</button>
    </div>
  </div>
</template>

<style scoped>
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
  max-height: 260px;
  overflow-y: auto;
  border: 1px solid #e3e3e3;
  border-radius: 8px;
}
.person {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 7px 12px;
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
.person.off {
  cursor: default;
}
.person.off .person-name {
  color: #8a8a8a;
}
.noacc {
  color: #8a5300;
}
.grant {
  margin-left: auto;
  flex: none;
  text-align: right;
  max-width: 200px;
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
