<script setup lang="ts">
// Journal du garage : chaque changement, par qui et quand. Peut se limiter à un objet (un inventaire complet…).
import { onMounted, ref, watch } from 'vue'
import { get, errorMessage } from '../api'

const props = defineProps<{ subjectType?: string; subjectId?: number; compact?: boolean }>()

interface Entry {
  id: number
  action: string
  label: string
  user: string | null
  subject_type: string | null
  subject_id: number | null
  data: Record<string, unknown>
  created_at: string
}

const FILTERS = [
  { key: '', label: 'Tout' },
  { key: 'vehicle.', label: 'Véhicules' },
  { key: 'inventory.', label: 'Inventaires simples' },
  { key: 'campaign.', label: 'Inventaires complets' },
  { key: 'user.', label: 'Équipe et droits' },
  { key: 'settings.', label: 'Réglages' },
  { key: 'location.', label: 'Lieux' },
  { key: 'zone.', label: 'Zones' },
]
const filter = ref('')
const list = ref<Entry[] | null>(null)
const error = ref('')

async function load() {
  error.value = ''
  const q = new URLSearchParams({ limit: '300' })
  if (filter.value) q.set('action', filter.value)
  if (props.subjectType) q.set('subject_type', props.subjectType)
  if (props.subjectId) q.set('subject_id', String(props.subjectId))
  try {
    list.value = (await get<{ data: Entry[] }>(`/activity?${q}`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
watch(filter, load)

const fmt = (iso: string) => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })

/** Résumé lisible des données enregistrées. */
function summary(e: Entry): string {
  const d = e.data ?? {}
  const parts: string[] = []
  const val = (v: unknown): string => (Array.isArray(v) ? v.join(', ') : v === true ? 'oui' : v === false ? 'non' : v === null || v === undefined ? '-' : String(v))
  for (const [k, v] of Object.entries(d)) {
    if (v && typeof v === 'object' && !Array.isArray(v) && 'from' in (v as object) && 'to' in (v as object)) {
      const c = v as { from: unknown; to: unknown }
      parts.push(`${k} : ${val(c.from)} → ${val(c.to)}`)
    } else if (['from', 'to'].includes(k)) {
      continue
    } else if (typeof v !== 'object' || Array.isArray(v)) {
      if (Array.isArray(v) && v.length > 6) parts.push(`${k} : ${v.length} éléments`)
      else parts.push(`${k} : ${val(v)}`)
    }
  }
  if ('from' in d || 'to' in d) parts.unshift(`${val(d.from)} → ${val(d.to)}`)
  return parts.join(' · ')
}
</script>

<template>
  <div class="col" style="gap: 10px">
    <div v-if="!subjectType" class="row" style="gap: 8px">
      <label class="lbl" style="max-width: 260px">
        <span class="sr-only">Filtrer</span>
        <select v-model="filter" class="f f-sm">
          <option v-for="f in FILTERS" :key="f.key" :value="f.key">{{ f.label }}</option>
        </select>
      </label>
    </div>
    <p v-if="error" class="alert alert-error" role="alert">{{ error }} <button type="button" class="btn-link" @click="load">Réessayer</button></p>
    <div class="table-wrap">
      <table class="t">
        <thead><tr><th>Date</th><th>Action</th><th>Par</th><th>Détail</th></tr></thead>
        <tbody>
          <tr v-if="!list && !error"><td colspan="4"><span class="skel" style="display: block; width: 200px; height: 14px" /></td></tr>
          <tr v-for="e in list ?? []" :key="e.id">
            <td class="soft" style="white-space: nowrap">{{ fmt(e.created_at) }}</td>
            <td style="font-weight: 500">{{ e.label }}</td>
            <td class="soft">{{ e.user ?? 'Système' }}</td>
            <td class="small soft" style="max-width: 520px; word-break: break-word">{{ summary(e) }}</td>
          </tr>
          <tr v-if="list && !list.length"><td colspan="4" class="muted">Rien dans le journal pour l'instant.</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
