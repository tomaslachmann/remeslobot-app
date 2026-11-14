import assert from 'node:assert/strict';
import { test } from 'node:test';
import { greetingNamed } from '../src/modes/realtime/greeting/greeting.ts';
import { cachedPhrase } from '../src/speech/phrase-cache.ts';

function start(name: string | null, say: ((text: string, id: string) => void) | null = null) {
  const sent: Record<string, any>[] = [];
  const tags: string[] = [];
  greetingNamed(name).start({
    send: (event) => sent.push(event), log() {}, instructions: 'INSTRUKCE', profile: null,
    opening: 'Dobrý den, jsem Bára, AI asistentka řemeslníka.', tagNextResponse: (phase) => tags.push(phase), say,
  });
  return { sent, tags };
}

test('greet=code: úvodní větu řekne hlas z kódu a model ji má v rozhovoru jako svou zprávu, odpověď se nežádá', () => {
  const said: string[] = [];
  const { sent } = start('code', (text) => said.push(text));
  assert.deepEqual(said, ['Dobrý den, jsem Bára, AI asistentka řemeslníka.']);
  assert.deepEqual(sent.map((event) => event.type), ['conversation.item.create']);
  assert.equal(sent[0]!.item.role, 'assistant');
  assert.equal(sent[0]!.item.content[0].text, 'Dobrý den, jsem Bára, AI asistentka řemeslníka.');
});

test('greet=code bez vlastního hlasu výstupu selže hned', () => {
  assert.throws(() => start('code', null));
});

test('greet=model žádá pozdrav od modelu ve fázi greeting, bez přepínače relace nic neříká', () => {
  const model = start('model');
  assert.deepEqual(model.sent.map((event) => event.type), ['response.create']);
  assert.deepEqual(model.tags, ['greeting']);
  assert.equal(greetingNamed('model').byModel, true);
  assert.deepEqual(start(null).sent, []);
  assert.throws(() => greetingNamed('nic'));
});

test('pevná věta se syntetizuje jednou, další použití bere zvuk z cache', async () => {
  let synths = 0;
  const synth = async () => { synths++; return Buffer.from('pcm'); };
  const [first, second] = await Promise.all([cachedPhrase('hlas|věta-test', synth), cachedPhrase('hlas|věta-test', synth)]);
  await cachedPhrase('hlas|věta-test', synth);
  assert.equal(synths, 1);
  assert.equal(first, second);
  await assert.rejects(cachedPhrase('hlas|spadne', async () => { throw new Error('síť'); }));
  await cachedPhrase('hlas|spadne', synth);
  assert.equal(synths, 2, 'neúspěch se neukládá');
});
