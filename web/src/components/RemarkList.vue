<script setup lang="ts">
// Remarques sur l'état des véhicules notées pendant un inventaire (pare-brise cassé, pneu crevé…).
import type { VehicleRemark } from '../types'

defineProps<{
  remarks: VehicleRemark[]
  /** Afficher le véhicule (listes d'un inventaire) ; inutile sur la fiche du véhicule. */
  showVehicle?: boolean
  /** Afficher l'inventaire d'origine (fiche du véhicule). */
  showCampaign?: boolean
}>()

const when = (iso: string) => new Date(iso).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
</script>

<template>
  <ul class="rl">
    <li v-for="r in remarks" :key="r.id" class="rl-item">
      <a v-if="r.photo_url" :href="r.photo_url" target="_blank" rel="noopener" class="rl-photo" title="Voir la photo">
        <img :src="r.photo_url" alt="Photo du défaut" loading="lazy" />
      </a>
      <div class="rl-body">
        <div v-if="showVehicle" class="rl-car">
          <RouterLink v-if="r.vehicle" :to="`/vehicles/${r.vehicle.id}`">{{ r.vehicle.label }}</RouterLink>
          <span v-else>Véhicule inconnu</span>
          <span class="muted small">{{ r.vehicle?.plate ?? r.vehicle?.vin ?? r.identifier }}</span>
          <span v-if="r.vehicle?.type" class="vt">{{ r.vehicle.type }}</span>
        </div>
        <div v-if="r.tags.length" class="rl-tags">
          <span v-for="t in r.tags" :key="t.key" class="cpill amber">{{ t.label }}</span>
        </div>
        <p v-if="r.text" class="rl-text">{{ r.text }}</p>
        <span class="small muted">
          {{ when(r.noted_at) }}<template v-if="r.user"> · {{ r.user }}</template>
          <template v-if="r.location || r.zone"> · {{ [r.location, r.zone].filter(Boolean).join(' · ') }}</template>
          <template v-if="showCampaign && r.campaign"> · {{ r.campaign }}</template>
        </span>
      </div>
    </li>
  </ul>
</template>

<style scoped>
.rl {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
}
.rl-item {
  display: flex;
  gap: 12px;
  padding: 10px 0;
  border-top: 1px solid #f0f0f0;
}
.rl-item:first-child {
  border-top: 0;
  padding-top: 0;
}
.rl-photo {
  flex: none;
}
.rl-photo img {
  width: 64px;
  height: 48px;
  object-fit: cover;
  border-radius: 6px;
  display: block;
}
.rl-body {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}
.rl-car {
  display: flex;
  gap: 8px;
  align-items: baseline;
  flex-wrap: wrap;
  font-weight: 500;
}
.rl-tags {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}
.rl-text {
  margin: 0;
  font-size: 14px;
  white-space: pre-line;
}
</style>
