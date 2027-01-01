import test from 'node:test';
import assert from 'node:assert/strict';
import { stableToolNames, todoTools } from './tool-contract.js';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { execFile } from 'node:child_process';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { fileURLToPath } from 'node:url';

const base = process.env.LIFEOS_TEST_BASE_URL;
test('disposable MySQL app: API CRUD, browser persistence and real MCP', { skip: !base }, async () => {
  const origin = new URL(base);
  assert.ok(['localhost', '127.0.0.1'].includes(origin.hostname), 'Integration test must use localhost');
  const context = JSON.parse(await readFile(new URL('../../.secrets/api-test-context.json', import.meta.url), 'utf8'));
  assert.match(context.database, /^lifeos_api_test_[a-f0-9]{12}$/);
  const request = async (method, path, body, expected = 200) => {
    const res = await fetch(base + '/api/v1/' + path, { method, headers: { Authorization: `Bearer ${context.token}`, 'Content-Type': 'application/json' }, ...(body !== undefined ? { body: JSON.stringify(body) } : {}) });
    assert.equal(res.status, expected, `${method} ${path}`);
    assert.match(res.headers.get('cache-control'), /\bno-store\b/);
    assert.equal(res.headers.get('x-content-type-options'), 'nosniff');
    return (await res.json()).data;
  };
  const missing = await fetch(base + '/api/v1/health');
  assert.equal(missing.status, 401);
  assert.equal((await missing.json()).error.code, 'unauthorized');
  const wrong = await fetch(base + '/api/v1/health', { headers: { Authorization: 'Bearer wrong' } });
  assert.equal(wrong.status, 401);
  assert.equal((await request('GET', 'health')).ok, true);
  assert.equal((await request('GET', 'dashboard')).timezone, 'UTC');
  const beforeFinance = await request('GET', 'finance');
  const oldIncome = (await request('GET', 'finance/incomes')).find(income => income.id === 'airshoes')?.amount || 0;
  const expectedBalance = beforeFinance.income_total - oldIncome + 50000000 - beforeFinance.expense_total - 450000;
  const goal = await request('POST', 'goals', { title: 'Build studio', tasks: [{ title: 'Repair walls' }], measures: [{ metric: 'Readiness', target: 8 }] }, 201);
  await request('PATCH', `goals/${goal.id}`, { title: 'Dream home studio' });
  assert.equal((await request('GET', `goals/${goal.id}`)).title, 'Dream home studio');
  const task = await request('POST', 'tasks', { source: 'goal', goal_id: goal.id, title: 'Buy panels' }, 201);
  assert.equal((await request('POST', `tasks/${task.id}/complete`, {})).done, true);
  const card = await request('POST', 'tasks', { source: 'kanban', board_id: 'fixture-board', column_id: 'todo', title: 'Deploy' }, 201);
  assert.equal((await request('POST', `tasks/${card.id}/complete`, {})).column_id, 'done');
  const expense = await request('POST', 'finance/expenses', { category_id: 'food', amount: 450000, date: '2026-10-07' }, 201);
  await request('POST', 'finance/incomes', { name: 'Airshoes', amount: 50000000 }, 201);
  assert.equal((await request('GET', 'finance')).balance, expectedBalance);
  await request('POST', 'habits/1/complete', {}); await request('POST', 'habits/1/complete', {});
  assert.equal((await request('GET', 'habits/today')).habits[0].done, true);
  await request('DELETE', 'habits/1/complete', {});
  const notes = await request('GET', 'notes');
  assert.ok(!JSON.stringify(notes).includes('NEVER_EXPOSE_SENTINEL'));
  await request('GET', 'notes/secret-sentinel', undefined, 404);
  const note = await request('POST', 'notes', { title: 'Studio Ideas', body: 'Panels' }, 201);

  // Existing browser login and state endpoints read the same MySQL documents.
  const cookies = res => res.headers.getSetCookie().map(c => c.split(';')[0]).join('; ');
  const page = await fetch(base + '/login.php');
  const token = (await page.text()).match(/name="_token" value="([^"]+)"/)?.[1];
  assert.ok(token, 'The sign-in form has a CSRF token');
  const login = await fetch(base + '/login.php', { method: 'POST', redirect: 'manual', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookies(page) }, body: new URLSearchParams({ username: 'api-fixture', password: 'fixture-only-password', _token: token }) });
  assert.equal(login.status, 302);
  const cookie = cookies(login);
  const session = await fetch(base + '/state.php', { headers: { Cookie: cookie } });
  const saved = await session.json();
  assert.ok(JSON.parse(saved.data.edi_goals_v1).goals.some(g => g.id === goal.id));
  assert.ok(JSON.parse(saved.data.daramd_v1).expenses.some(e => e.id === expense.id));
  assert.ok(JSON.parse(saved.data.edi_notes_v1).notes.some(n => n.id === note.id));
  await request('PATCH', `goals/${goal.id}`, { notes: 'External update' });
  const stale = await fetch(base + '/state.php', { method: 'PUT', headers: { Cookie: cookie, 'Content-Type': 'application/json', 'X-CSRF-Token': saved.csrf }, body: JSON.stringify({ key: 'edi_goals_v1', value: saved.data.edi_goals_v1, revision: saved.revisions.edi_goals_v1 }) });
  assert.equal(stale.status, 409);

  const mcp = new Client({ name: 'local-api-test', version: '1.0' });
  try {
    await mcp.connect(new StdioClientTransport({ command: process.execPath, args: [fileURLToPath(new URL('../src/index.js', import.meta.url))], env: { ...process.env, LIFEOS_BASE_URL: base, LIFEOS_API_TOKEN: context.token }, stderr: 'pipe' }));
    assert.deepEqual((await mcp.listTools()).tools.map(t => t.name).sort(), stableToolNames);
    const dashboard = await mcp.callTool({ name: 'lifeos_query', arguments: { type: 'dashboard' } });
    assert.equal(dashboard.structuredContent.data.finance.balance, expectedBalance);
    const created = await mcp.callTool({ name: 'lifeos_create_goal', arguments: { title: 'MCP Studio', deadline: '2027-01-07' } });
    assert.equal(created.isError, undefined);
    await request('DELETE', `goals/${created.structuredContent.data.id}`);
  } finally { await mcp.close(); }

  // A whole handoff: the user in the browser session, the agent as an MCP client with its own token.
  const browser = async (path, method = 'GET', body, expected = 200) => {
    const res = await fetch(base + path, { method, headers: { Cookie: cookie, Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': saved.csrf }, ...(body ? { body: JSON.stringify(body) } : {}) });
    assert.equal(res.status, expected, `${method} ${path}`);
    return (await res.json()).data;
  };
  const todoId = 'handoff-todo', handoff = `/todo-handoffs.php?id=${todoId}`;
  const state = await (await fetch(base + '/state.php', { headers: { Cookie: cookie } })).json();
  const saveTodos = async (task, revision) => {
    const res = await fetch(base + '/state.php', { method: 'PUT', headers: { Cookie: cookie, 'Content-Type': 'application/json', 'X-CSRF-Token': saved.csrf }, body: JSON.stringify({ key: 'edi_todos_v1', value: JSON.stringify({ tasks: [task], lists: [] }), revision }) });
    assert.equal(res.status, 200);
  };
  const todo = { id: todoId, title: 'Compare two suppliers', notes: 'Budget is 100', due: '', done: false, subtasks: [] };
  await saveTodos(todo, state.revisions.edi_todos_v1 ?? null);
  const agentToken = (await browser('/agent-tokens.php', 'POST', { name: 'Test agent' }, 201)).token;
  const agent = new Client({ name: 'agent-test', version: '1.0' });
  try {
    await agent.connect(new StdioClientTransport({ command: process.execPath, args: [fileURLToPath(new URL('../src/index.js', import.meta.url))], env: { ...process.env, LIFEOS_BASE_URL: base, LIFEOS_API_TOKEN: agentToken } }));
    assert.deepEqual((await agent.listTools()).tools.map(t => t.name).sort(), todoTools);
    const use = async (name, args = {}) => { const result = await agent.callTool({ name, arguments: args }); assert.equal(result.isError, undefined, result.content[0].text); return result.structuredContent.data; };
    assert.equal(await use('lifeos_claim_todo'), null, 'Nothing is handed off yet');
    await browser(handoff, 'POST', { action: 'give', purpose: 'work' });
    const first = await use('lifeos_claim_todo');
    assert.equal(first.todo.notes, 'Budget is 100');
    await use('lifeos_propose_plan', { id: todoId, claim_id: first.claim_id, plan: { estimate_minutes: 30, steps: [{ action: 'Call both' }], sources: [{ url: 'https://example.org/prices', title: 'Prices' }] } });
    await use('lifeos_ask_question', { id: todoId, claim_id: first.claim_id, question: 'Is delivery included?', suggested_answer: 'Yes' });
    assert.equal((await browser('/todo-handoffs.php'))[0].question, 'Is delivery included?');
    await browser(handoff, 'POST', { action: 'answer', answer: 'No, separate' });
    const second = await use('lifeos_claim_todo', { id: todoId });
    assert.equal(second.activity.at(-1).content, 'No, separate');
    assert.equal(second.plan.steps[0].action, 'Call both');
    assert.equal((await agent.callTool({ name: 'lifeos_finish_todo', arguments: { id: todoId, claim_id: first.claim_id, report: 'Old claim' } })).isError, true);
    await use('lifeos_finish_todo', { id: todoId, claim_id: second.claim_id, report: 'The second one is cheaper.' });
    const waiting = await browser('/todo-handoffs.php');
    assert.deepEqual([waiting.length, waiting[0].state, waiting[0].title], [1, 'done', 'Compare two suppliers']);
    const after = await (await fetch(base + '/state.php', { headers: { Cookie: cookie } })).json();
    assert.equal(JSON.parse(after.data.edi_todos_v1).tasks[0].done, false, 'Only the user completes a todo');
    await saveTodos({ ...todo, done: true }, after.revisions.edi_todos_v1);
    assert.deepEqual(await browser('/todo-handoffs.php'), []);

    // The planner worker as its own process, with a model that is played here.
    const planId = 'plan-todo';
    const open = await (await fetch(base + '/state.php', { headers: { Cookie: cookie } })).json();
    await saveTodos({ ...todo, id: planId, title: 'File taxes' }, open.revisions.edi_todos_v1);
    await browser(`/todo-handoffs.php?id=${planId}`, 'POST', { action: 'give', purpose: 'plan' });
    const inputs = { dimension_id: 'finance', consequence: 3, estimate_minutes: 90, lead_days: 14 };
    const step = { action: 'Collect the slips', minutes: 10, payoff: 'You can start', watch_out: '', done_when: 'All in one folder', route: 'you' };
    const answers = [{ trivial: false, discipline: 'Tax', reason: 'Several parts.', ...inputs }, { disciplines: ['Tax'], expert_checks: ['Credits'], only_user_knows: [], look_up: ['The deadline'], source_standard: 'The tax office', stakes: 'A late fee' }, { summary: 'File on time.', ...inputs, steps: [step, step, step] }];
    answers.push(answers[2]);
    const model = createServer((req, res) => { req.resume(); res.setHeader('Content-Type', 'application/json'); res.end(JSON.stringify({ choices: [{ message: { content: JSON.stringify(answers.shift()) } }], usage: { prompt_tokens: 10, completion_tokens: 10 } })); });
    // The app reaches only the one local address that run-api-integration.sh allows.
    const modelUrl = process.env.LIFEOS_LOCAL_AI_BASE_URL;
    await new Promise(resolve => model.listen(new URL(modelUrl).port, '127.0.0.1', resolve));
    await browser('/finance-analysis.php', 'POST', { action: 'save', provider: 'openai_compatible', baseUrl: modelUrl, key: '', model: 'test' });
    const { connections } = await (await fetch(base + '/finance-analysis.php', { headers: { Cookie: cookie, Accept: 'application/json' } })).json();
    const setAi = async body => { const res = await fetch(base + '/finance-analysis.php', { method: 'POST', headers: { Cookie: cookie, 'Content-Type': 'application/json', 'X-CSRF-Token': saved.csrf }, body: JSON.stringify(body) }); assert.equal(res.status, 200); return res.json(); };
    await setAi({ action: 'price', id: connections[0].id, model: 'test', input: 1, output: 1 });
    assert.equal((await setAi({ action: 'feature', feature: 'planner', enabled: true, limit: 1 })).features.planner.state, 'ready');
    const plannerToken = (await browser('/agent-tokens.php', 'POST', { name: 'Planner', scopes: ['todos:read', 'todos:agent', 'ai:plan'] }, 201)).token;
    const stateDir = await mkdtemp(join(tmpdir(), 'lifeos-planner-'));
    try {
      const { stdout } = await promisify(execFile)(process.execPath, [fileURLToPath(new URL('../../planner/src/index.js', import.meta.url)), '--once'], { timeout: 30000, env: { PLANNER_TOKEN: plannerToken, LIFEOS_BASE_URL: base, PLANNER_STATE_DIR: stateDir } });
      assert.match(stdout, / planned$/m);
      assert.equal(Math.round((await setAi({ action: 'feature', feature: 'planner' })).features.planner.spent * 1e6), 80, 'Four answers of 20 tokens are booked');
      assert.ok(!stdout.includes('File taxes') && !stdout.includes(plannerToken), 'The log holds no content and no token');
    } finally { model.close(); await rm(stateDir, { recursive: true, force: true }); }
    const learned = await (await fetch(base + '/api/v1/todo-agent/playbooks', { headers: { Authorization: `Bearer ${agentToken}` } })).json();
    assert.deepEqual([learned.data[0].discipline, learned.data[0].version, learned.data[0].expert_checks], ['tax', 1, ['Credits']]);
    const planned = await use('lifeos_get_todo', { id: planId });
    assert.deepEqual([planned.handoff.state, planned.plan.state, planned.plan.steps.length, planned.plan.brief.disciplines], ['done', 'proposed', 3, ['Tax']]);
    assert.match(planned.activity.at(-1).content, /File on time/);
  } finally { await agent.close(); }
  await request('DELETE', `notes/${note.id}`);
  await request('DELETE', `tasks/${card.id}`);
  await request('DELETE', `goals/${goal.id}`);
});
