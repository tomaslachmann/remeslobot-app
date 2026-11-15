import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createServer, type IncomingMessage } from 'node:http';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, test } from 'node:test';
import { loadApiProvider } from 'promptfoo';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { main } from '../src/main.ts';
import { MAX_OUTPUT_TOKENS } from '../src/providers/JudgeProvider.ts';
import { openai } from '../src/providers/openai/openai.ts';
import { PROMPTFOO_ENTRY } from '../src/viewer/viewer.ts';
import { COMPLETE, ITEMS, KEY_GUARDS, jobPromptfoo } from './fixtures.ts';

/*
 * Skutečný poskytovatel promptfoo bez OpenAI: tělo požadavku přímo z `getOpenAiBody` a celý `main` proti
 * místnímu falešnému serveru. Špatný klíč v `solOptions` by jinak prošel a poznal by se až při
 * zaplaceném běhu. Klíč je vymyšlený a požadavky končí na 127.0.0.1.
 */

jobPromptfoo();

test('tělo pro OpenAI nese model, úsilí, strop výstupu a striktní schéma', async () => {
  for (const kind of [conversation, changeSentence]) {
    const provider = (await loadApiProvider(openai.promptfooId(openai.defaultModel), { options: openai.options(kind, 'medium') })) as unknown as {
      getOpenAiBody(prompt: string, context: unknown): Promise<{ body: Record<string, unknown> }>;
    };
    const messages = [{ role: 'system', content: 'S' }, { role: 'user', content: 'U' }];
    const { body } = await provider.getOpenAiBody(JSON.stringify(messages), { vars: {}, prompt: { raw: 'p', label: 'l' } });

    assert.equal(body.model, 'gpt-6.1-sol');
    assert.deepEqual(body.reasoning, { effort: 'medium' });
    assert.equal(body.max_output_tokens, MAX_OUTPUT_TOKENS);
    assert.deepEqual(body.text, { format: { type: 'json_schema', name: kind.schema.name, schema: kind.schema.schema, strict: true } });
    assert.deepEqual(body.input, messages);
  }
});

type Reply = { status: number; body: object };

let reply: Reply;
let directory: string;
const requests: { authorization: string | undefined; body: Record<string, unknown> }[] = [];

const read = async (request: IncomingMessage) => {
  let text = '';
  for await (const chunk of request) {
    text += String(chunk);
  }

  return JSON.parse(text) as Record<string, unknown>;
};

const server = createServer(async (request, response) => {
  requests.push({ authorization: request.headers.authorization, body: await read(request) });
  response.writeHead(reply.status, { 'content-type': 'application/json' }).end(JSON.stringify(reply.body));
});

// Bez `cache_write_tokens` promptfoo cenu gpt-6.1-sol nespočítá a útrata je „neznámá“ (test níž).
const USAGE = { input_tokens: 1000, input_tokens_details: { cached_tokens: 0, cache_write_tokens: 0 }, output_tokens: 100, total_tokens: 1100 };

const answer = (status: string, text: string, usage: object = USAGE) => ({
  id: 'resp_1',
  status,
  model: 'gpt-6.1-sol',
  output: [{ type: 'message', role: 'assistant', status, content: [{ type: 'output_text', text }] }],
  usage,
});

/** Posoudí jediný rozhovor skutečným poskytovatelem; vrátí kód ukončení, řádek a útratu. */
async function judgeConversation(next: Reply) {
  reply = next;
  const exportPath = join(directory, 'run.judgments.json');
  const verdicts = join(directory, 'judge-verdicts.json');
  writeFileSync(exportPath, JSON.stringify({ ...COMPLETE, runs: [COMPLETE.runs[0]], items: [ITEMS.conversation] }));
  const summary = join(directory, `summary-${requests.length}.md`);
  const code = await main([exportPath, verdicts], { ...KEY_GUARDS, JUDGE_PROVIDER: 'openai', OPENAI_API_KEY: process.env.OPENAI_API_KEY, GITHUB_STEP_SUMMARY: summary });
  const output = JSON.parse(readFileSync(verdicts, 'utf8'));

  return { code, row: output.rows[0], spend: output.openai_cost_usd as number | null, summary: readFileSync(summary, 'utf8'), file: readFileSync(verdicts, 'utf8') };
}

before(async () => {
  directory = mkdtempSync(join(tmpdir(), 'sol-provider-'));
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  process.env.OPENAI_API_KEY = 'test-not-a-key';
  process.env.OPENAI_BASE_URL = `http://127.0.0.1:${(server.address() as AddressInfo).port}/v1`;
});

after(() => {
  delete process.env.OPENAI_BASE_URL;
  delete process.env.OPENAI_API_KEY;
  server.close();
  rmSync(directory, { recursive: true, force: true });
});

test('odpověď skutečného poskytovatele je verdikt s cenou podle ceníku gpt-6.1-sol', async () => {
  const { code, row, spend } = await judgeConversation({ status: 200, body: answer('completed', JSON.stringify({ verdict: 'holds', reason: 'Ano.' })) });

  assert.equal(code, 0);
  assert.deepEqual([row.status, row.sol_pass], ['judged', true]);
  const { authorization, body } = requests.at(-1)!;
  assert.equal(authorization, 'Bearer test-not-a-key');
  assert.equal(body.model, 'gpt-6.1-sol');
  assert.deepEqual((body.input as { role: string }[]).map((message) => message.role), ['system', 'user']);
  // 1000 vstupních po 2 USD a 100 výstupních po 10 USD za milion tokenů (ADR 0045).
  assert.ok(Math.abs(spend! - 0.003) < 1e-9, String(spend));
});

test('z běhu vznikne export pro prohlížeč s odpovědí a verdiktem; klíč v něm ani v databázi není', async () => {
  await judgeConversation({ status: 200, body: answer('completed', JSON.stringify({ verdict: 'fails', reason: 'Slíbil termín.' })) });
  assert.equal(requests.at(-1)!.authorization, 'Bearer test-not-a-key');
  const file = join(directory, 'judge-results.json');
  const { OPENAI_API_KEY: _key, ...keyless } = process.env;

  execFileSync(process.execPath, [PROMPTFOO_ENTRY, 'export', 'eval', 'latest', '-o', file], { env: keyless, stdio: 'pipe' });

  const exported = JSON.parse(readFileSync(file, 'utf8'));
  const [result] = exported.results.results;
  assert.equal(result.response.output, ITEMS.conversation.text[0]);
  assert.equal(result.success, false);
  assert.match(result.gradingResult.reason, /Slíbil termín\./);
  assert.deepEqual(result.vars.claims, ITEMS.conversation.claims);
  const database = process.env.PROMPTFOO_CONFIG_DIR!;
  const stored = readdirSync(database, { withFileTypes: true }).filter((entry) => entry.isFile()).map((entry) => readFileSync(join(database, entry.name), 'latin1'));
  for (const text of [readFileSync(file, 'utf8'), ...stored]) {
    assert.equal(text.includes('test-not-a-key'), false);
  }
});

test('když OpenAI nenahlásí zápis do mezipaměti, cena chybí a útrata je neznámá, ne nula', async () => {
  const { code, row, spend, summary } = await judgeConversation({
    status: 200,
    body: answer('completed', JSON.stringify({ verdict: 'holds', reason: 'Ano.' }), { input_tokens: 1000, output_tokens: 100, total_tokens: 1100 }),
  });

  assert.equal(code, 0);
  assert.equal(row.status, 'judged');
  assert.equal(spend, null);
  assert.match(summary, /Útrata soudce: neznámá/);
});

test('nedokončená odpověď není verdikt, je neposouzeno a platí se', async () => {
  const { code, row, spend } = await judgeConversation({ status: 200, body: answer('incomplete', '{"verdict":"ho') });

  assert.equal(code, 1);
  assert.equal(row.status, 'not_judged');
  assert.ok(Math.abs(spend! - 0.003) < 1e-9, String(spend));
});

test('odmítnutý klíč je pevná hláška, text od serveru se nikam nedostane', async () => {
  const { code, row, spend, summary, file } = await judgeConversation({ status: 401, body: { error: { message: 'Incorrect API key provided: sk-secret-123', code: 'invalid_api_key' } } });

  assert.equal(code, 1);
  assert.equal(row.status, 'not_judged');
  assert.match(row.sol_reason, /OPENAI_API_KEY/);
  assert.equal(spend, null);
  assert.equal(`${summary}${file}`.includes('sk-secret'), false);
});

// Tvrdý limit OpenAI (ADR 0045). Bez `type: insufficient_quota` ho promptfoo 0.125.1 bere za běžný limit
// rychlosti a čeká do `PROMPTFOO_MAX_EVAL_TIME_MS`. Mapování kódu až po prvním běhu; dnes musí aspoň platit,
// že je to „neposouzeno“ a běh skončí.
const SPEND_LIMIT = { message: 'Project spend limit exceeded.', code: 'project_spend_limit_exceeded' };

async function judgeWithinLimit(error: object) {
  process.env.PROMPTFOO_MAX_EVAL_TIME_MS = '1500';
  try {
    const started = Date.now();
    const result = await judgeConversation({ status: 429, body: { error } });

    return { ...result, elapsed: Date.now() - started };
  } finally {
    delete process.env.PROMPTFOO_MAX_EVAL_TIME_MS;
  }
}

test('limit útraty bez type: insufficient_quota čeká do časového limitu a je neposouzeno', async () => {
  const { code, row, elapsed } = await judgeWithinLimit({ ...SPEND_LIMIT, type: 'invalid_request_error' });

  assert.equal(code, 1);
  assert.equal(row.status, 'not_judged');
  assert.ok(elapsed >= 1400, String(elapsed));
});

test('limit útraty s type: insufficient_quota skončí hned a je neposouzeno', async () => {
  const { code, row, elapsed } = await judgeWithinLimit({ ...SPEND_LIMIT, type: 'insufficient_quota' });

  assert.equal(code, 1);
  assert.equal(row.status, 'not_judged');
  assert.ok(elapsed < 1400, String(elapsed));
});
