import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer, type IncomingMessage } from 'node:http';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, test } from 'node:test';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { main } from '../src/main.ts';
import { MAX_OUTPUT_TOKENS } from '../src/providers/JudgeProvider.ts';
import { COMPLETE, ITEMS, KEY_GUARDS, jobPromptfoo } from './fixtures.ts';

/*
 * Skutečný poskytovatel promptfoo pro Anthropic proti místnímu falešnému serveru: tělo požadavku (model, úsilí,
 * strukturovaný výstup) a útrata ze skutečného `usage` podle ceníku Opusu 5.5 ($4 / $20 za milion tokenů).
 * Klíč je vymyšlený, požadavky končí na 127.0.0.1.
 */

jobPromptfoo();

const requests: { key: string | string[] | undefined; body: Record<string, unknown> }[] = [];
let directory: string;

const read = async (request: IncomingMessage) => {
  let text = '';
  for await (const chunk of request) {
    text += String(chunk);
  }

  return JSON.parse(text) as Record<string, unknown>;
};

const server = createServer(async (request, response) => {
  requests.push({ key: request.headers['x-api-key'], body: await read(request) });
  const message = {
    id: 'msg_1',
    type: 'message',
    role: 'assistant',
    model: 'claude-opus-5-5',
    content: [{ type: 'text', text: JSON.stringify({ verdict: 'holds', reason: 'Ano.' }) }],
    stop_reason: 'end_turn',
    stop_sequence: null,
    usage: { input_tokens: 1000, output_tokens: 100 },
  };
  response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify(message));
});

before(async () => {
  directory = mkdtempSync(join(tmpdir(), 'judge-anthropic-'));
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  process.env.ANTHROPIC_API_KEY = 'test-not-a-key';
  process.env.ANTHROPIC_BASE_URL = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
});

after(() => {
  delete process.env.ANTHROPIC_BASE_URL;
  delete process.env.ANTHROPIC_API_KEY;
  server.close();
  rmSync(directory, { recursive: true, force: true });
});

test('výchozí soudce pošle Opusu 5.5 úsilí, strop výstupu a strukturovaný výstup; útrata je ze skutečného usage', async () => {
  const exportPath = join(directory, 'run.judgments.json');
  const verdicts = join(directory, 'verdicts.json');
  const summary = join(directory, 'summary.md');
  writeFileSync(exportPath, JSON.stringify({ ...COMPLETE, runs: [COMPLETE.runs[0]], items: [ITEMS.conversation] }));

  const code = await main([exportPath, verdicts], { ...KEY_GUARDS, ANTHROPIC_API_KEY: process.env.ANTHROPIC_API_KEY, GITHUB_STEP_SUMMARY: summary });

  assert.equal(code, 0);
  const { key, body } = requests.at(-1)!;
  assert.equal(key, 'test-not-a-key');
  assert.equal(body.model, 'claude-opus-5-5');
  assert.equal(body.max_tokens, MAX_OUTPUT_TOKENS);
  assert.deepEqual(body.output_config, { effort: 'medium', format: { type: 'json_schema', schema: conversation.schema.schema } });
  assert.equal(body.tool_choice, undefined);
  assert.equal((body.thinking as { type?: string } | undefined)?.type === 'disabled', false);
  const output = JSON.parse(readFileSync(verdicts, 'utf8'));
  assert.deepEqual([output.judge, output.provider, output.rows[0].status], ['claude-opus-5-5', 'anthropic', 'judged']);
  // 1000 vstupních po 4 USD a 100 výstupních po 20 USD za milion tokenů.
  assert.ok(Math.abs(output.openai_cost_usd - 0.006) < 1e-9, String(output.openai_cost_usd));
  assert.match(readFileSync(summary, 'utf8'), /Soudce: anthropic claude-opus-5-5, posudků 1 z 500, útrata 0\.006000 z limitu 5\.00 USD/);
});
