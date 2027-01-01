<script setup lang="ts">
/** An amount in USD that is saved when the field is left. Empty means none, where that is allowed. */
const props = withDefaults(defineProps<{id:string; label:string; value:number|null; hint?:string; required?:boolean; save:(amount:number|null)=>Promise<boolean>}>(),{hint:'',required:false})
async function change(event:Event) {
  const field = event.target as HTMLInputElement
  const amount = field.value.trim()==='' ? null : field.valueAsNumber
  const valid = amount===null ? !props.required && !field.validity.badInput : field.validity.valid
  if (!valid || !await props.save(amount)) field.value = props.value===null ? '' : String(props.value)
}
</script>

<template>
  <div class="amount">
    <label :for="id">{{label}}</label>
    <input :id="id" :value="value??''" type="number" min="0" max="1000" step="any" inputmode="decimal" :placeholder="hint" :required="required" @change="change" @keydown.enter.prevent="($event.target as HTMLInputElement).blur()">
  </div>
</template>

<style scoped>
.amount{min-width:0}
.amount label{margin-top:0}
</style>
