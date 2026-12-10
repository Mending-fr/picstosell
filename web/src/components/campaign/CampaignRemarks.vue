<script setup lang="ts">
// Remarques sur l'état des véhicules notées pendant le comptage, filtrables par problème.
import { onMounted, ref, watch } from 'vue'
import { get, errorMessage } from '../../api'
import RemarkList from '../RemarkList.vue'
import type { Campaign, VehicleRemark } from '../../types'

const props = defineProps<{ campaign: Campaign }>()
const list = ref<VehicleRemark[] | null>(null)
const tags = ref<{ key: string; label: string }[]>([])
const tag = ref('')
const error = ref('')

async function load() {
  try {
    const r = await get<{ data: VehicleRemark[]; tags: { key: string; label: string }[] }>(`/campaigns/${props.campaign.id}/remarks${tag.value ? `?tag=${tag.value}` : ''}`)
    list.value = r.data
    tags.value = r.tags
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
watch(tag, load)
watch(() => props.campaign.remarks_count, load)
</script>

<template>
  <section class="card" aria-labelledby="rm-t">
    <div class="row between" style="gap: 10px; flex-wrap: wrap">
      <h2 id="rm-t">Remarques sur les véhicules <span class="muted" style="font-weight: 450">{{ campaign.remarks_count ?? list?.length ?? 0 }}</span></h2>
      <select v-if="tags.length" v-model="tag" class="f f-sm" style="width: auto" aria-label="Filtrer par problème">
        <option value="">Tous les défauts</option>
        <option v-for="t in tags" :key="t.key" :value="t.key">{{ t.label }}</option>
      </select>
    </div>
    <p v-if="error" class="alert alert-error" role="alert" style="margin: 0">{{ error }}</p>
    <p v-else-if="!list" class="small muted" style="margin: 0">Chargement…</p>
    <p v-else-if="!list.length" class="small muted" style="margin: 0">{{ tag ? 'Aucune remarque pour ce problème.' : 'Aucune remarque notée pendant le comptage.' }}</p>
    <RemarkList v-else :remarks="list" show-vehicle />
  </section>
</template>
