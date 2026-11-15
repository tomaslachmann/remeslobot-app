import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { judgeProvider, providerNames } from '../src/providers/registry.ts';
import { DEFAULT_MAX_CALLS, DEFAULT_MAX_COST_USD, judgeSettings } from '../src/settings.ts';

/* Registr dodavatelů a nastavení soudce z `JUDGE_*`, bez klíče a bez promptfoo. */

test('výchozí dodavatel je Anthropic s Opusem 5.5, strop $5 na běh', () => {
  for (const env of [{}, { JUDGE_PROVIDER: '' }]) {
    const settings = judgeSettings(env);

    assert.deepEqual([settings.provider.name, settings.model, settings.effort], ['anthropic', 'claude-opus-5-5', 'medium']);
    assert.deepEqual([settings.maxCostUsd, settings.maxCalls], [DEFAULT_MAX_COST_USD, DEFAULT_MAX_CALLS]);
    assert.equal(DEFAULT_MAX_COST_USD, 5);
  }
});

test('openai zůstává v registru, model, úsilí i stropy jdou přepsat z prostředí', () => {
  assert.deepEqual(providerNames().sort(), ['anthropic', 'openai']);
  const settings = judgeSettings({ JUDGE_PROVIDER: 'openai', JUDGE_MODEL: 'm', JUDGE_EFFORT: 'high', JUDGE_MAX_COST_USD: '1.5', JUDGE_MAX_CALLS: '10' });

  assert.deepEqual([settings.provider.keyVariable, settings.model, settings.effort, settings.maxCostUsd, settings.maxCalls], ['OPENAI_API_KEY', 'm', 'high', 1.5, 10]);
  assert.equal(judgeProvider('anthropic')!.keyVariable, 'ANTHROPIC_API_KEY');
});

test('neznámý dodavatel a neplatný strop jsou chyba s důvodem', () => {
  assert.throws(() => judgeSettings({ JUDGE_PROVIDER: 'gemini' }), /neznámý dodavatel soudce „gemini“, platí anthropic, openai/);
  for (const bad of ['0', '-1', 'abc']) {
    assert.throws(() => judgeSettings({ JUDGE_MAX_COST_USD: bad }), /JUDGE_MAX_COST_USD/);
  }
});

function keyCheck(env: Record<string, string>) {
  const directory = mkdtempSync(join(tmpdir(), 'key-check-'));
  const summary = join(directory, 'summary.md');
  try {
    const result = spawnSync(process.execPath, [new URL('../src/keyCheck.ts', import.meta.url).pathname], { encoding: 'utf8', env: { ...env, GITHUB_STEP_SUMMARY: summary, PATH: process.env.PATH ?? '' } });
    let text = '';
    try {
      text = readFileSync(summary, 'utf8');
    } catch {
      // Bez chyby se do shrnutí nic nepíše.
    }

    return { status: result.status, output: result.stdout + result.stderr, summary: text };
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

test('preflight hlídá klíč zvoleného dodavatele a hodnotu nevypisuje', () => {
  assert.equal(keyCheck({ ANTHROPIC_API_KEY: 'tajne-anthropic' }).status, 0);
  assert.equal(keyCheck({ JUDGE_PROVIDER: 'openai', OPENAI_API_KEY: 'tajne-openai' }).status, 0);

  const missing = keyCheck({ OPENAI_API_KEY: 'tajne-openai' });
  assert.equal(missing.status, 1);
  assert.match(missing.output, /ANTHROPIC_API_KEY/);
  assert.match(missing.summary, /chybí secret `ANTHROPIC_API_KEY`/);

  const wrongProvider = keyCheck({ JUDGE_PROVIDER: 'openai', ANTHROPIC_API_KEY: 'tajne-anthropic' });
  assert.equal(wrongProvider.status, 1);
  assert.match(wrongProvider.summary, /OPENAI_API_KEY/);
  for (const text of [missing.output, missing.summary, wrongProvider.output, wrongProvider.summary]) {
    assert.equal(/tajne-/.test(text), false);
  }
});

test('neznámý dodavatel v preflightu eval nepustí', () => {
  const result = keyCheck({ JUDGE_PROVIDER: 'gemini', ANTHROPIC_API_KEY: 'k' });

  assert.equal(result.status, 1);
  assert.match(result.summary, /neznámý dodavatel soudce/);
});

test('neplatný strop útraty shodí preflight, ať se neplatí eval, který by soudce stejně odmítl', () => {
  for (const bad of ['5,00', 'abc', '-1']) {
    const result = keyCheck({ ANTHROPIC_API_KEY: 'k', JUDGE_MAX_COST_USD: bad });

    assert.equal(result.status, 1, bad);
    assert.match(result.summary, /JUDGE_MAX_COST_USD/);
  }
  assert.equal(keyCheck({ ANTHROPIC_API_KEY: 'k', JUDGE_MAX_COST_USD: '5.00' }).status, 0);
});
