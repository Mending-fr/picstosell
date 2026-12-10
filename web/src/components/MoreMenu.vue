<script setup lang="ts">
// Bouton « Plus d'actions » avec son menu, pour ranger les actions secondaires d'une page.
import { nextTick, onBeforeUnmount, ref } from 'vue'

export interface MenuItem {
  label: string
  action: () => void
  danger?: boolean
  disabled?: boolean
}
defineProps<{ items: MenuItem[]; label?: string }>()

const open = ref(false)
const root = ref<HTMLElement | null>(null)
const btn = ref<HTMLElement | null>(null)
const pop = ref<HTMLElement | null>(null)
/** Le menu est placé par rapport à la fenêtre : un tableau (overflow) ne le coupe plus. */
const pos = ref<Record<string, string>>({})
function place() {
  const b = btn.value?.getBoundingClientRect()
  if (!b) return
  const h = pop.value?.offsetHeight ?? 0
  const below = window.innerHeight - b.bottom - 8
  const up = h > below && b.top - 8 > below
  pos.value = {
    right: `${Math.max(8, window.innerWidth - b.right)}px`,
    ...(up ? { bottom: `${window.innerHeight - b.top + 4}px` } : { top: `${b.bottom + 4}px` }),
  }
}
function close() {
  open.value = false
  stop()
}
function onDoc(e: MouseEvent) {
  if (root.value && !root.value.contains(e.target as Node)) open.value = false
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') open.value = false
}
function toggle() {
  open.value = !open.value
  if (open.value) {
    document.addEventListener('mousedown', onDoc)
    document.addEventListener('keydown', onKey)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
    place()
    nextTick(place)
  } else stop()
}
function stop() {
  document.removeEventListener('mousedown', onDoc)
  document.removeEventListener('keydown', onKey)
  window.removeEventListener('scroll', close, true)
  window.removeEventListener('resize', close)
}
function run(i: MenuItem) {
  open.value = false
  stop()
  i.action()
}
onBeforeUnmount(stop)
</script>

<template>
  <div ref="root" class="mm">
    <button ref="btn" type="button" class="btn" :aria-expanded="open" aria-haspopup="menu" @click="toggle">
      {{ label ?? "Plus d'actions" }}
      <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
    </button>
    <div v-if="open" ref="pop" class="mm-pop" role="menu" :style="pos">
      <button v-for="i in items" :key="i.label" type="button" role="menuitem" class="mm-i" :class="{ danger: i.danger }" :disabled="i.disabled" @click="run(i)">{{ i.label }}</button>
    </div>
  </div>
</template>

<style scoped>
.mm {
  position: relative;
}
.mm-pop {
  position: fixed;
  z-index: 60;
  min-width: 220px;
  background: #fff;
  border-radius: 12px;
  padding: 6px;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.16), 0 0 0 1px rgba(0, 0, 0, 0.06);
  display: flex;
  flex-direction: column;
}
.mm-i {
  text-align: left;
  border: 0;
  background: none;
  border-radius: 8px;
  padding: 7px 10px;
  font-size: 13px;
  color: var(--ink);
}
.mm-i:hover:not(:disabled) {
  background: #f1f1f1;
}
.mm-i.danger {
  color: var(--red-ink);
}
</style>
