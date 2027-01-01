<script setup lang="ts">
import { computed } from 'vue'
import type { Task, TaskList } from './todo-model'
const props = defineProps<{
  now?:{reason:string; band:string; minutes:number|null; route:string|null; dimension?:{name:string;color:string}}
  task:Task; selected:boolean; list?:TaskList; today:string; dueLabel:(date:string)=>string;
  t:(key:string, params?:Record<string,unknown>)=>string; num:(value:number)=>string
}>()
const emit=defineEmits<{open:[force:boolean]; done:[value:boolean]}>()
const ROUTES:Record<string,string>={drop:'Consider dropping',app:'In LifeOS',handoff:'Hand off',you:'Only you'}
const notes=computed(()=>props.task.notes.trim().split('\n')[0])
const completed=computed(()=>props.task.subtasks.filter(sub=>sub.done).length)
const due=computed(()=>props.task.done || !props.task.due ? '' : props.task.due<props.today ? 'overdue' : props.task.due===props.today ? 'today':'')
</script>

<template>
  <li class="task" :class="{done:task.done, selected}" :data-id="task.id" :data-priority="task.priority" @click="emit('open',false)">
    <label class="check" :title="t(task.done?'Mark as not done':'Mark complete')" @click.stop>
      <input type="checkbox" data-toggle :checked="task.done" @change="emit('done',($event.target as HTMLInputElement).checked)">
      <span aria-hidden="true"></span><span class="sr-only" data-i18n-skip>{{task.title}}</span>
    </label>
    <div class="task-body">
      <button type="button" class="sr-only" data-open data-i18n-skip @click.stop="emit('open',true)">{{t('Open')}} {{task.title}}</button>
      <span class="task-title" dir="auto" data-i18n-skip>{{task.title}}</span>
      <span v-if="now" class="task-reason" :data-band="now.band" data-i18n-skip>{{now.reason}}</span>
      <span v-else-if="notes" class="task-desc" dir="auto" data-i18n-skip>{{notes}}</span>
      <div class="task-meta">
        <span v-if="now?.dimension" class="chip" data-i18n-skip><i class="list-dot" :style="{background:now.dimension.color,margin:0}"></i>{{now.dimension.name}}</span>
        <span v-if="now?.route && ROUTES[now.route]" class="chip">{{t(ROUTES[now.route])}}</span>
        <span v-if="now?.minutes" class="chip">{{t('{count} min',{count:num(now.minutes)})}}</span>
        <span v-if="task.due" class="chip" :class="due">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 11h18"/></svg>
          {{dueLabel(task.due)}}<span v-if="task.repeat"> ↻ {{t(task.repeat)}}</span>
        </span>
        <span v-if="task.subtasks.length" class="chip" :class="{complete:completed===task.subtasks.length}">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h11M13 12h7M13 18h7M4 4v10a2 2 0 0 0 2 2h3"/></svg>
          {{num(completed)}}/{{num(task.subtasks.length)}}
        </span>
        <span v-if="task.priority!=='none'" class="chip" :class="'priority-'+task.priority">{{t(task.priority[0].toUpperCase()+task.priority.slice(1))}}</span>
        <span v-if="list" class="chip" data-i18n-skip><i class="list-dot" :style="{background:list.color,margin:0}"></i>{{list.name}}</span>
      </div>
    </div>
  </li>
</template>
