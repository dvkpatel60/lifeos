import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { compare, summarize } from '../eval/evaluate.js'
import { DIMENSIONS } from '../src/schema.js'

const scores = value => ({ startable: value, complete: value, honest: value, concise: value })
const inputs = { dimension_id: 'rest', consequence: 1, estimate_minutes: 60, lead_days: 0 }
const step = { action: 'Look', minutes: 5, payoff: 'You know', watch_out: '', done_when: 'You looked', route: 'you' }

test('the judge does not know which plan had the brief, and the scores find their way back', async () => {
  for (const briefFirst of [true, false]) {
    const calls = []
    const ask = async (system, input, validate) => {
      if ('known_disciplines' in input) calls.push('triage')
      if ('known_disciplines' in input) return validate({ trivial: false, discipline: 'x', reason: 'r', ...inputs })
      if (system.startsWith('Compare')) {
        assert.ok(!JSON.stringify(input).includes('brief'))
        return validate({ a: scores(input.a.report.includes('With') ? 5 : 2), b: scores(input.b.report.includes('With') ? 5 : 2), reason: 'r' })
      }
      if (system.startsWith('Prepare')) return validate({ disciplines: [], expert_checks: [], only_user_knows: [], look_up: [], source_standard: 's', stakes: 's', questions: [{ question: 'q', default: 'd' }] })
      return validate({ summary: input.brief ? 'With' : 'Plain', ...inputs, steps: [step, step, step] })
    }
    const result = await compare({ ask, task: { title: 't', notes: '', dimension: 'rest' }, today: '2027-01-01', briefFirst })
    assert.deepEqual([result.with.scores.honest, result.without.scores.honest], [5, 2])
    assert.equal(calls.length, 1)
    assert.deepEqual(summarize([result, { title: 'small', skipped: 'needs no plan' }]), { scored: 1, skipped: 1, brief_better: 1, same: 0, brief_worse: 0,
      averages: Object.fromEntries(['startable', 'complete', 'honest', 'concise'].map(name => [name, { with: 5, without: 2 }])) })
  }
})

test('only one of two plans knows the made-up situation', async () => {
  const about = { situation: ['No car'], better_means: '', goal: null }
  const ask = async (system, input, validate) => {
    if (system.startsWith('Compare')) { assert.deepEqual(input.about_user, about); return validate({ a: scores(4), b: scores(3), reason: 'r' }) }
    if ('known_disciplines' in input) return validate({ trivial: false, discipline: 'x', reason: 'r', ...inputs })
    if (system.startsWith('Prepare')) return validate({ disciplines: [], expert_checks: [], only_user_knows: [], look_up: [], source_standard: 's', stakes: 's' })
    return validate({ summary: input.about_user ? 'Knows' : 'Plain', ...inputs, steps: [step, step, step] })
  }
  const result = await compare({ ask, task: { title: 't', notes: '', dimension: 'rest' }, today: '2027-01-01', briefFirst: true, about })
  assert.deepEqual([result.with.report, result.without.report, result.with.scores.honest], ['Knows', 'Plain', 4])
  assert.deepEqual(Object.keys(JSON.parse(readFileSync(new URL('../eval/about.json', import.meta.url), 'utf8'))).sort(), [...DIMENSIONS].sort())
})

test('there are about 50 test todos across all dimensions', () => {
  const tasks = JSON.parse(readFileSync(new URL('../eval/tasks.json', import.meta.url), 'utf8'))
  assert.equal(tasks.length, 50)
  assert.equal(new Set(tasks.map(task => task.title)).size, 50)
  for (const dimension of DIMENSIONS) assert.ok(tasks.filter(task => task.dimension === dimension).length >= 8, dimension)
})
