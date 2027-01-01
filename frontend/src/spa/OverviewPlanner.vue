<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { addDays } from '../../../public_html/assets/due-alerts-model.mjs'
import { overviewEntries, plannerMatches } from '../../../public_html/assets/overview-planner-model.mjs'
import OverviewPlanCard from './OverviewPlanCard.vue'
import { normalize, splitNow } from './todo-model'
import { reasonText, useTodoRanking } from './useTodoRanking'

const props = defineProps({active:Boolean})
const { t, date, digits, number, locale } = window.lifeOsI18n
const dates = window.lifeOsDates
const storage = window.appStorage
const life = new AbortController()
const search = ref(null), grid = ref(null), query = ref('')
const today = ref(dates.day()), first = ref(today.value), clock = ref(dates.clock()), now = ref(Date.now())
const snapshot = shallowRef({})
const { ranked, dimensions, status:rankStatus, refresh:refreshRanking } = useTodoRanking()
const NEXT = 3, FOUND = 8
const payments = shallowRef([]), confirmedRange = ref(''), unavailable = ref(false)
let pending, financeTimer, tick, paymentClock = 0, enabled = false
const last = computed(() => addDays(first.value,2))
const range = computed(() => first.value + '/' + last.value)
const pretty = (day,options) => date(dates.utcDate(day),{timeZone:'UTC',...options})
const displayedRange = computed(() => {
  // The date preference is external storage, invalidated with the snapshot.
  void snapshot.value
  const short = {month:'short',day:'numeric'}
  const formatter = new Intl.DateTimeFormat(locale(),{...short,year:'numeric',timeZone:'UTC'})
  return typeof formatter.formatRange === 'function' ? formatter.formatRange(dates.utcDate(first.value),dates.utcDate(last.value))
    : pretty(first.value,short) + ' – ' + pretty(last.value,{...short,year:'numeric'})
})
const items = computed(() => overviewEntries({
  ...snapshot.value,
  payments:confirmedRange.value === range.value ? payments.value : [],
  goalDone:goal => goal.status === 'completed' || window.LifeGoalProgress?.result(goal,null).pct === 100,
  currency:window.lifeOsCurrency?.unit(),
}))
const searchText = computed(() => query.value.trim())
const openTodos = computed(() => normalize({tasks:snapshot.value.tasks}).tasks.filter(task => !task.done))
const reasons = computed(() => new Map((ranked.value ?? []).map(row => [row.id,reasonText(row,dimensions.value,t,number)])))
// The same order as Do next in Todo. A search looks through every open todo.
const next = computed(() => {
  const {focus,rest} = splitNow(openTodos.value,ranked.value,today.value)
  return searchText.value ? [...focus,...rest].filter(task => plannerMatches(task,searchText.value)).slice(0,FOUND) : focus.slice(0,NEXT)
})
const dailyGroups = computed(() => {
  const groups = new Map([0,1,2].map(offset => [addDays(first.value,offset),{allDay:[],hours:new Map(),count:0}]))
  for (const item of items.value.schedule) {
    const day = groups.get(item.date)
    if (!day || !plannerMatches(item,searchText.value)) continue
    day.count++
    if (!item.time) day.allDay.push(item)
    else {
      const hour = Number(item.time.slice(0,2))
      if (!day.hours.has(hour)) day.hours.set(hour,[])
      day.hours.get(hour).push(item)
    }
  }
  return groups
})
const counts = computed(() => {
  const map = new Map()
  for (const day of dailyGroups.value.values()) for (const [hour,entries] of day.hours) map.set(hour,Math.max(entries.length,map.get(hour) || 0))
  return map
})
const hours = computed(() => {
  if (!counts.value.size) return []
  const start = Math.min(8,...counts.value.keys()), end = Math.max(17,...counts.value.keys())
  return Array.from({length:end-start + 1},(_,offset) => start + offset)
})
const cardPitch = 50
const allDaySize = computed(() => (Math.min(3,Math.max(1,...[...dailyGroups.value.values()].map(day => day.allDay.length))) * cardPitch + 13) + 'px')
const heightFor = hour => Math.max(35,(counts.value.get(hour) || 0) * cardPitch + 8) + 'px'
const hourText = hour => digits(String(hour).padStart(2,'0') + ':00')
const clockParts = computed(() => /^([01]\d|2[0-3]):([0-5]\d)$/.exec(clock.value.time || ''))
const currentHour = computed(() => clockParts.value ? Number(clockParts.value[1]) : -1)
const clockPosition = computed(() => (clockParts.value ? Number(clockParts.value[2]) / 60 * 100 : 0) + '%')

function read(key) {
  try { return JSON.parse(storage.getItem(key) || '{}') || {} }
  catch { return {} }
}
function updateSnapshot() {
  now.value = Date.now()
  clock.value = dates.clock()
  const day = dates.day()
  if (day !== today.value) {
    if (first.value === today.value) first.value = day
    today.value = day
  }
  snapshot.value = {
    tasks:read('edi_todos_v1').tasks,
    boards:read('kanban_boards_v1').boards,
    goals:read('edi_goals_v1').goals,
  }
}
async function fetchPayments(force = false) {
  const key = range.value
  if (pending?.key === key || (!force && confirmedRange.value === key)) return
  pending?.controller.abort()
  const controller = new AbortController()
  const running = {key,controller}
  pending = running
  unavailable.value = false
  const qs = new URLSearchParams({start:first.value,end:last.value})
  try {
    const response = await fetch('/finance-obligations.php?' + qs,{signal:controller.signal,cache:'no-store',redirect:'error',headers:{Accept:'application/json'}})
    if (!response.ok) throw new Error('Finance schedule unavailable')
    const body = await response.json()
    if (pending !== running || range.value !== key) return
    if (!Array.isArray(body?.data?.occurrences)) throw new Error('Unexpected finance schedule response')
    payments.value = body.data.occurrences
    confirmedRange.value = key
    paymentClock = Date.now()
  } catch (error) {
    if (pending === running && error.name !== 'AbortError') unavailable.value = true
  } finally {
    if (pending === running) pending = null
  }
}
function sync() {
  if (!props.active || !enabled) return
  updateSnapshot()
  void refreshRanking()
  clearTimeout(financeTimer)
  financeTimer = setTimeout(() => { if (props.active) void fetchPayments(Date.now()-paymentClock > 10000) },250)
}
function showDay(step) {
  first.value = step ? addDays(first.value,step) : today.value
  unavailable.value = false
  void nextTick(() => { if (grid.value) grid.value.scrollLeft = 0 })
  void fetchPayments()
}
function shortcut(event) {
  if (!props.active || event.key !== '/' || event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return
  if (document.querySelector('dialog[open]') || event.target?.closest?.('input,textarea,select,[contenteditable],[role="textbox"]')) return
  event.preventDefault()
  search.value?.focus()
}
function open(item) {
  const {page,...params} = item
  window.lifeOsSpa?.navigate(page,{...params,source:'overview'})
}
onMounted(async () => {
  await window.appStorageReady
  if (life.signal.aborted) return
  enabled = true
  updateSnapshot()
  if (props.active) { void fetchPayments(); void refreshRanking() }
  window.addEventListener('app-storage-change',sync,{signal:life.signal})
  window.addEventListener('focus',sync,{signal:life.signal})
  document.addEventListener('keydown',shortcut,{signal:life.signal})
  tick = setInterval(sync,60000)
})
watch(() => props.active,sync)
onBeforeUnmount(() => {
  life.abort()
  pending?.controller.abort()
  pending = null
  clearInterval(tick)
  clearTimeout(financeTimer)
})
</script>

<template>
  <section id="overview-planner" class="overview-planner" data-lifeos-overview-vue aria-labelledby="overview-planner-title">
    <div class="plan-toolbar">
      <div class="plan-heading"><h2 id="overview-planner-title">{{ t('Your day') }}</h2></div>
      <div class="plan-toolbar-actions">
        <label class="plan-search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="10.5" cy="10.5" r="5.5"/><path d="m15 15 5 5"/></svg>
          <input id="overview-search" ref="search" v-model="query" type="search" :placeholder="t('Search schedule or todos')" :aria-label="t('Search schedule or todos')" aria-keyshortcuts="/" maxlength="120">
          <kbd aria-hidden="true">/</kbd>
        </label>
        <a class="plan-button plan-calendar-link" href="#calendar">{{ t('Open Calendar') }} <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M5 15 15 5M6 5h9v9"/></svg></a>
      </div>
    </div>
    <div class="plan-layout">
      <aside class="plan-inbox" aria-labelledby="overview-next-title">
        <div class="plan-inbox-header"><h3 id="overview-next-title">{{ t('Do next') }}</h3>
          <a class="plan-icon-link" href="#todo" :aria-label="t('Open Todo')"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M5 15 15 5M6 5h9v9"/></svg></a></div>
        <p v-if="rankStatus === 'loading' && openTodos.length" class="plan-inbox-empty plan-next-note" role="status">{{ t('Ranking your tasks…') }}</p>
        <ol v-else id="overview-next-list" class="plan-inbox-list plan-next-list">
          <li v-if="!next.length" class="plan-inbox-empty"><strong>{{ t(searchText ? 'No matching items' : 'Nothing needs you now') }}</strong></li>
          <li v-for="task in next" :key="task.id">
            <button type="button" class="plan-item plan-kind-todo" :data-record="'next:' + task.id" @click="open({page:'todo',taskId:task.id})">
              <i class="plan-marker" aria-hidden="true"></i>
              <span class="plan-item-content"><strong dir="auto" :title="task.title" data-i18n-skip>{{ task.title }}</strong><small v-if="reasons.get(task.id)">{{ reasons.get(task.id) }}</small></span>
            </button>
          </li>
        </ol>
      </aside>
      <section class="plan-schedule" aria-labelledby="overview-range">
        <div class="plan-rangebar">
          <h3 id="overview-range" aria-live="polite">{{ displayedRange }}</h3>
          <div class="plan-range-controls">
            <button id="overview-today" type="button" class="plan-button" @click="showDay(0)">{{ t('Today') }}</button>
            <button id="overview-prev" type="button" class="plan-button plan-arrow" :aria-label="t('Previous three days')" @click="showDay(-3)"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m12 5-5 5 5 5"/></svg></button>
            <button id="overview-next" type="button" class="plan-button plan-arrow" :aria-label="t('Next three days')" @click="showDay(3)"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m8 5 5 5-5 5"/></svg></button>
          </div>
        </div>
        <div id="overview-days" ref="grid" class="plan-days" tabindex="0" role="group" aria-labelledby="overview-range" :style="{'--plan-allday-size':allDaySize}">
          <div class="plan-time-rail" aria-hidden="true">
            <span class="plan-day-heading plan-rail-heading">{{ t('Time') }}</span>
            <span class="plan-allday plan-rail-allday">{{ t('All day') }}</span>
            <span v-for="hour in hours" :key="hour" class="plan-hour-rail" :style="{minHeight:heightFor(hour)}">{{ hourText(hour) }}</span>
          </div>
          <section v-for="[key,day] in dailyGroups" :key="key" class="plan-day" :class="{'is-today':key === today}" :data-day="key"
            :aria-label="pretty(key,{weekday:'long',month:'long',day:'numeric'})">
            <header class="plan-day-heading">
              <span class="plan-day-date">
                <span class="plan-weekday">{{ pretty(key,{weekday:'short'}) }}</span>
                <time :datetime="key" :aria-current="key === today ? 'date' : undefined">{{ pretty(key,{day:'numeric'}) }}</time>
              </span>
              <span v-if="day.count" class="plan-day-load" :aria-label="t('Scheduled items: {count}',{count:number(day.count)})">{{ number(day.count) }}</span>
            </header>
            <div class="plan-allday" :aria-label="t('All day')">
              <p v-if="!day.allDay.length" class="plan-empty-day">{{ t(day.hours.size ? 'No all-day items' : searchText ? 'No matching items' : 'No items due') }}</p>
              <OverviewPlanCard v-for="item in day.allDay" :key="item.key" :item="item" @open="open" />
            </div>
            <div v-for="hour in hours" :key="hour" class="plan-hour" :class="{'has-items':day.hours.get(hour)?.length}" :style="{minHeight:heightFor(hour)}">
              <time v-if="clock.date === key && currentHour === hour" class="plan-current-time" :datetime="clock.time" :style="{'--plan-current-position':clockPosition}"
                :aria-label="t('Current time: {time}',{time:digits(clock.time)})"><span>{{ digits(clock.time) }}</span></time>
              <OverviewPlanCard v-for="item in day.hours.get(hour) || []" :key="item.key" :item="item" @open="open" />
            </div>
          </section>
        </div>
        <p id="overview-finance-status" class="plan-notice" role="status" :hidden="!unavailable">{{ unavailable ? t('Financial dues unavailable. Refresh to retry.') : '' }}</p>
      </section>
    </div>
  </section>
</template>
