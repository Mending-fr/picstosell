<script setup lang="ts">
// Carte d'un inventaire : un point par voiture lue avec sa position.
// Au survol, une petite fiche : photo du scan (ou de la voiture), plaque, modèle.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import type { InventoryPlate } from '../types'

const props = defineProps<{ found: InventoryPlate[]; unknown: InventoryPlate[] }>()
const emit = defineEmits<{ open: [p: InventoryPlate] }>()

const el = ref<HTMLDivElement | null>(null)
const satellite = ref(true)
let map: L.Map | null = null
let layer: L.LayerGroup | null = null
let tiles: L.TileLayer | null = null

/** Point survolé : la fiche est dessinée au-dessus de la page (hors de la carte, pour ne pas être coupée). */
const hover = ref<{ p: InventoryPlate; x: number; y: number } | null>(null)

function showCard(p: InventoryPlate, latlng: L.LatLng) {
  if (!map || !el.value) return
  const pt = map.latLngToContainerPoint(latlng)
  const box = el.value.getBoundingClientRect()
  hover.value = { p, x: box.left + pt.x, y: box.top + pt.y }
}

function setTiles() {
  if (!map) return
  tiles?.remove()
  tiles = satellite.value
    ? L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
        maxZoom: 21,
        maxNativeZoom: 19,
        attribution: 'Imagerie © Esri',
      })
    : L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 21,
        maxNativeZoom: 19,
        attribution: '© OpenStreetMap',
      })
  tiles.addTo(map)
}

function draw() {
  if (!map || !layer) return
  layer.clearLayers()
  const pts: L.LatLngExpression[] = []
  const add = (p: InventoryPlate, kind: 'found' | 'unknown') => {
    if (p.lat == null || p.lng == null) return
    const m = L.circleMarker([p.lat, p.lng], {
      radius: 8,
      weight: 2,
      color: '#fff',
      fillColor: kind === 'found' ? '#1f9d55' : '#1f6feb',
      fillOpacity: 1,
    })
    m.on('mouseover', () => showCard(p, m.getLatLng()))
    m.on('mouseout', () => (hover.value = null))
    m.on('click', () => emit('open', p))
    m.addTo(layer!)
    pts.push([p.lat, p.lng])
  }
  props.found.forEach((p) => add(p, 'found'))
  props.unknown.forEach((p) => add(p, 'unknown'))
  if (pts.length) map.fitBounds(L.latLngBounds(pts), { padding: [40, 40], maxZoom: 20 })
}

onMounted(() => {
  if (!el.value) return
  map = L.map(el.value, { zoomControl: true, scrollWheelZoom: false })
  map.setView([46.6, 2.4], 5)
  map.on('movestart zoomstart', () => (hover.value = null))
  setTiles()
  layer = L.layerGroup().addTo(map)
  draw()
})
watch(() => [props.found, props.unknown], draw)
watch(satellite, setTiles)
const hideOnScroll = () => (hover.value = null)
window.addEventListener('scroll', hideOnScroll, true)
onBeforeUnmount(() => {
  window.removeEventListener('scroll', hideOnScroll, true)
  map?.remove()
})
</script>

<template>
  <div class="im-wrap">
    <div ref="el" class="im-map" role="region" aria-label="Carte du parking" />
    <div class="im-legend">
      <span><i class="dot found" /> Retrouvées</span>
      <span><i class="dot unknown" /> Hors parc</span>
      <button type="button" class="btn-link" @click="satellite = !satellite">{{ satellite ? 'Voir le plan' : 'Voir la vue satellite' }}</button>
    </div>
  </div>
  <Teleport to="body">
    <div v-if="hover" class="im-card" :class="{ below: hover.y < 240 }" :style="{ left: `${hover.x}px`, top: `${hover.y}px` }" role="tooltip">
      <img v-if="hover.p.image_url ?? hover.p.vehicle?.cover_url" :src="(hover.p.image_url ?? hover.p.vehicle?.cover_url)!" alt="" />
      <div class="im-body">
        <span class="im-plate">{{ hover.p.vehicle?.plate ?? hover.p.plate }}</span>
        <span class="im-label">{{ hover.p.vehicle?.label ?? 'Pas dans le parc' }}</span>
        <span class="im-meta">Vue {{ hover.p.seen }} fois{{ hover.p.image_url ? ' · photo du scan' : '' }}</span>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.im-wrap {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.im-map {
  height: 420px;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.08);
  z-index: 0;
}
.im-legend {
  display: flex;
  gap: 16px;
  align-items: center;
  font-size: 13px;
  color: var(--soft, #5a6172);
}
.im-legend .btn-link {
  margin-left: auto;
}
.dot {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  margin-right: 4px;
  vertical-align: -1px;
}
.dot.found {
  background: #1f9d55;
}
.dot.unknown {
  background: #1f6feb;
}
</style>

<style>
/* Fiche au survol d'un point : posée au-dessus du point, par-dessus toute la page. */
.im-card {
  position: fixed;
  z-index: 1000;
  transform: translate(-50%, calc(-100% - 14px));
  pointer-events: none;
  display: flex;
  flex-direction: column;
  width: 200px;
  background: #fff;
  border-radius: 10px;
  overflow: hidden;
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.22);
  font-family: inherit;
}
/* Point trop près du haut de la fenêtre : la fiche passe sous le point. */
.im-card.below {
  transform: translate(-50%, 14px);
}
.im-card img {
  width: 200px;
  height: 120px;
  object-fit: cover;
  display: block;
}
.im-body {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 8px 10px;
  white-space: normal;
}
.im-plate {
  font-family: ui-monospace, Menlo, monospace;
  font-weight: 700;
  font-size: 14px;
}
.im-label {
  font-weight: 600;
  font-size: 13px;
}
.im-meta {
  font-size: 12px;
  color: #5a6172;
}
</style>
