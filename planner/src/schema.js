/** Checks for model answers. They return a clean copy, or throw a message that the model can act on. */
export const DIMENSIONS = ['spirituality', 'health', 'relationships', 'finance', 'self-growth', 'rest']
export const ROUTES = ['drop', 'app', 'handoff', 'you']

export const text = (value, name, max, required = true) => {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (required && !clean) throw new Error(`"${name}" must be a non-empty text.`)
  if ([...clean].length > max) throw new Error(`"${name}" must have at most ${max} characters.`)
  return clean
}
export const whole = (value, name, min, max) => {
  if (!Number.isInteger(value) || value < min || value > max) throw new Error(`"${name}" must be a whole number from ${min} to ${max}.`)
  return value
}
const choice = (value, name, options) => {
  if (!options.includes(value)) throw new Error(`"${name}" must be one of: ${options.join(', ')}.`)
  return value
}
export const list = (value, name, min, max) => {
  if (!Array.isArray(value) || value.length < min || value.length > max) throw new Error(`"${name}" must be a list with ${min} to ${max} items.`)
  return value
}
const texts = (value, name, max) => list(value ?? [], name, 0, max).map(item => text(item, name, 300))

/** Lower case with single spaces, to find a quote in a page. */
export const flat = value => value.replace(/\s+/g, ' ').trim().toLowerCase()
/** All numbers in a text, whatever separators it uses: 1,310.00 and 1310 are the same. */
export const numbers = value => [...value.matchAll(/\d[\d.,]*/g)].map(([match]) => {
  const clean = match.replace(/[.,]+$/, '')
  return Number(/[.,]\d{1,2}$/.test(clean) ? clean.replace(/[.,](?=\d{3})/g, '').replace(',', '.') : clean.replace(/[.,]/g, ''))
})

const LINK = /(?:https?:\/\/|www\.)[^\s)"]*/gi
const AMOUNT = /[$€£]\s?\d[\d.,]*|\d[\d.,]*\s?(?:[$€£%]|(?:USD|CAD|EUR|GBP|dollars|percent)\b)/gi
/** An address, price or rate that the user did not write and that was not looked up can only come from the model's memory. */
function fromTodo(answer, source) {
  const known = numbers(source)
  for (const value of Object.values(answer).flat(2)) {
    if (typeof value === 'object' && value) continue
    const invented = String(value).match(LINK)?.find(link => !source.includes(link.replace(/[.,;:]+$/, '')))
      ?? String(value).match(AMOUNT)?.find(amount => !numbers(amount).every(number => known.includes(number)))
    if (invented) throw new Error(`Do not state links, prices or rates ("${invented}"). Make looking it up a step instead.`)
  }
  return answer
}

/** A search engine sees these, so nothing that could identify a person. */
export const phrase = value => {
  const clean = text(value, 'searches', 120)
  if (/\S@\S|\d{5,}/.test(clean)) throw new Error('"searches" must not contain addresses, account numbers or anything else personal.')
  return clean
}

const inputs = value => ({
  dimension_id: choice(value.dimension_id, 'dimension_id', DIMENSIONS),
  consequence: whole(value.consequence, 'consequence', 0, 3),
  estimate_minutes: whole(value.estimate_minutes, 'estimate_minutes', 1, 100000),
  lead_days: whole(value.lead_days, 'lead_days', 0, 3650),
})

export const validTriage = value => {
  if (typeof value.trivial !== 'boolean') throw new Error('"trivial" must be true or false.')
  return { trivial: value.trivial, discipline: text(value.discipline, 'discipline', 60).toLowerCase(), shopping: text(value.shopping ?? '', 'shopping', 100, false), reason: text(value.reason, 'reason', 300), ...inputs(value) }
}

export const validBrief = source => value => fromTodo({
  disciplines: texts(value.disciplines, 'disciplines', 4),
  expert_checks: texts(value.expert_checks, 'expert_checks', 8),
  only_user_knows: texts(value.only_user_knows, 'only_user_knows', 6),
  look_up: texts(value.look_up, 'look_up', 6),
  source_standard: text(value.source_standard, 'source_standard', 300),
  stakes: text(value.stakes, 'stakes', 300),
  searches: list(value.searches ?? [], 'searches', 0, 3).map(phrase),
  questions: list(value.questions ?? [], 'questions', 0, 2).map(item => ({ question: text(item?.question, 'question', 400), suggested: text(item.default, 'default', 200) })),
}, source)

export const validPlan = source => value => ({
  summary: fromTodo({ summary: text(value.summary, 'summary', 600) }, source).summary,
  ...inputs(value),
  steps: list(value.steps, 'steps', 3, 6).map(step => fromTodo({
    action: text(step?.action, 'action', 300),
    minutes: whole(step.minutes, 'minutes', 1, 100000),
    payoff: text(step.payoff, 'payoff', 500),
    watch_out: text(step.watch_out, 'watch_out', 500, false),
    done_when: text(step.done_when, 'done_when', 500),
    route: choice(step.route, 'route', ROUTES),
  }, source)),
})
