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

const esc = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)

function card(p: InventoryPlate): string {
  const img = p.image_url ?? p.vehicle?.cover_url
  const label = p.vehicle?.label ?? 'Pas dans le parc'
  return `<div class="im-card">
    ${img ? `<img src="${esc(img)}" alt="" />` : ''}
    <div class="im-body">
      <span class="im-plate">${esc(p.vehicle?.plate ?? p.plate)}</span>
      <span class="im-label">${esc(label)}</span>
      <span class="im-meta">Vue ${p.seen} fois${p.image_url ? ' · photo du scan' : ''}</span>
    </div>
  </div>`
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
    m.bindTooltip(card(p), { direction: 'top', offset: [0, -8], className: 'im-tip', opacity: 1 })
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
  setTiles()
  layer = L.layerGroup().addTo(map)
  draw()
})
watch(() => [props.found, props.unknown], draw)
watch(satellite, setTiles)
onBeforeUnmount(() => map?.remove())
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
/* Fiche au survol d'un point (rendue par Leaflet hors du composant). */
.im-tip {
  padding: 0;
  border: 0;
  border-radius: 10px;
  overflow: hidden;
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.22);
}
.im-card {
  display: flex;
  flex-direction: column;
  width: 200px;
  font-family: inherit;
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
