<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { saveMinimum, type Minimums } from './useTodoRanking'
import type { Dimension, Translate } from './growth-types'

const props = defineProps<{dimension:Dimension; minimums:Minimums; ready:boolean; t:Translate; number:(value:number)=>string}>()
const emit = defineEmits<{saved:[]}>()
const MOST = 200
const current = computed(()=>props.minimums[props.dimension.id])
const entry = ref<number|''>('')
const saving = ref(false), failed = ref(false)
watch([()=>props.dimension.id,()=>current.value?.minimum],()=>{ entry.value=current.value?.minimum ?? ''; failed.value=false },{immediate:true})

async function save() {
  const value = entry.value==='' ? 0 : Math.min(MOST,Math.max(0,Math.round(Number(entry.value))))
  if (saving.value || value===(current.value?.minimum ?? 0)) return
  saving.value=true; failed.value=false
  try { await saveMinimum(props.dimension.id,value || null); emit('saved') }
  catch { failed.value=true }
  finally { saving.value=false }
}
</script>

<template>
  <form class="minimum" @submit.prevent="save">
    <label for="weeklyMinimum">{{ t('Weekly minimum') }}</label>
    <input id="weeklyMinimum" v-model="entry" type="number" inputmode="numeric" min="0" :max="MOST" step="1" :placeholder="t('None')" :disabled="!ready||saving" aria-describedby="weeklyMinimumHelp" @change="save">
    <p id="weeklyMinimumHelp">
      <strong v-if="current">{{ t('{done} of {minimum} in the last 7 days.',{done:number(current.done),minimum:number(current.minimum)}) }}</strong>
      {{ t('Counts finished todos and check-ins of linked habits.') }}
    </p>
    <p v-if="failed" class="minimum-error" role="alert">{{ t('Unable to save. Please retry.') }}</p>
  </form>
</template>
