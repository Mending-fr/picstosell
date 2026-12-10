<script setup lang="ts">
// Affiche la confirmation demandée par askConfirm (voir confirm.ts).
import AppModal from './AppModal.vue'
import { answerConfirm, confirmState } from '../confirm'
</script>

<template>
  <AppModal v-if="confirmState.open" :title="confirmState.open.title" @close="answerConfirm(false)">
    <div class="col cf">
      <p v-if="confirmState.open.message" class="cf-msg">{{ confirmState.open.message }}</p>
      <div v-if="confirmState.open.subjects?.length" class="cf-subjects">
        <span v-for="s in confirmState.open.subjects" :key="s" class="cf-subject">{{ s }}</span>
      </div>
      <ul v-if="confirmState.open.points?.length" class="cf-points">
        <li v-for="pt in confirmState.open.points" :key="pt">{{ pt }}</li>
      </ul>
    </div>
    <template #footer>
      <button type="button" class="btn" @click="answerConfirm(false)">Annuler</button>
      <button type="button" class="btn" :class="confirmState.open.danger ? 'btn-danger' : 'btn-primary'" @click="answerConfirm(true)">
        {{ confirmState.open.confirm ?? 'Confirmer' }}
      </button>
    </template>
  </AppModal>
</template>

<style scoped>
.cf {
  gap: 12px;
}
.cf-msg {
  margin: 0;
  font-size: 14px;
  line-height: 1.45;
}
.cf-subjects {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.cf-subject {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  border-radius: 999px;
  background: #f1f1f1;
  font-size: 13px;
  font-weight: 600;
}
.cf-points {
  margin: 0;
  padding: 10px 14px 10px 30px;
  border-radius: 8px;
  background: #f7f7f7;
  font-size: 13px;
  color: #444;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
</style>
