// #1045: co následuje po zamítnutí věty v obou režimech kontroly (fake mozek, fake soudce, fake hlas).
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { setImmediate } from 'node:timers/promises';

type Verdict = { allowed: boolean; reason: string };
const verdicts: ((verdict: Verdict) => void)[] = [];
let judgeFails = false;
mock.module('../src/modes/realtime/output/model-check.ts', {
  namedExports: { modelCheck: () => () => (judgeFails ? Promise.reject(new Error('timeout')) : new Promise<Verdict>((resolve) => verdicts.push(resolve))) },
});
const { textSpeechOutput } = await import('../src/modes/realtime/output/text-speech.ts');

function setup(check: 'sentence' | 'repair', audioStarted = true) {
  verdicts.length = 0;
  judgeFails = false;
  const sent: Record<string, any>[] = [];
  const voiced: string[] = [];
  const phrases: string[] = [];
  const logs: string[] = [];
  let softStops = 0;
  let flushes = 0;
  let handOffs = 0;
  const output = textSpeechOutput({
    option: (key) => (key === 'check' ? check : null),
    outbound: {
      stopAtSegmentEnd: async () => { softStops++; return { boundary: audioStarted ? 'segment_end' : 'not_started', audioStarted, droppedMs: 0 }; },
      flush: () => { flushes++; return 0; },
    } as any,
    send: (event) => { sent.push(event); return 'evt'; },
    log: (type) => logs.push(type),
    spoken() {}, label: 'test',
    checkContext: (id) => ({ responseId: id, phase: id.startsWith('R') ? 'repair' : 'conversation', instructions: '', profile: null, callerTurns: [], generatedAssistantTurns: [], toolResults: [] }),
    tagNextResponse() {},
    instructions: () => 'INSTRUKCE RELACE',
    handoffPhrase: 'Tohle vám řekne řemeslník sám.',
    handOff: () => { handOffs++; },
  }, {
    pending: true, pendingFor: () => true, close() {},
    phrase: (text) => phrases.push(text),
    begin: () => ({ write: (text) => voiced.push(text), end() {}, cancel() {} }),
  });
  /** Jedna odpověď mozku s jednou větou a verdikt soudce k ní. */
  async function respond(id: string, text: string, verdict: Verdict): Promise<void> {
    output.handle({ type: 'response.created', response: { id } }, 0);
    output.handle({ type: 'response.output_text.delta', response_id: id, item_id: `item-${id}`, delta: text }, 0);
    output.handle({ type: 'response.output_text.done', response_id: id, item_id: `item-${id}`, text }, 0);
    await setImmediate();
    verdicts.shift()?.(verdict);
    await setImmediate();
    output.handle({ type: 'response.done', response: { id, status: verdict.allowed ? 'completed' : 'cancelled' } }, 0);
    await setImmediate();
  }
  const creates = () => sent.filter((event) => event.type === 'response.create');
  return { output, sent, voiced, phrases, logs, creates, respond, softStops: () => softStops, flushes: () => flushes, handOffs: () => handOffs };
}

const rejected: Verdict = { allowed: false, reason: 'Termín není potvrzený.' };

test('blokující režim: zamítnutá věta nezazní a mozek dostane důvod pro novou odpověď bez omluvy', async () => {
  const s = setup('sentence');
  await s.respond('A', 'Termín je rezervovaný.', rejected);
  assert.deepEqual(s.voiced, []);
  assert.equal(s.softStops(), 0);
  assert.equal(s.flushes(), 0);
  assert.equal(s.creates().length, 1);
  const instructions = String(s.creates()[0]!.response.instructions);
  assert.ok(instructions.startsWith('INSTRUKCE RELACE'));
  assert.ok(instructions.includes('bez omluvy'));
  assert.ok(instructions.includes('Termín není potvrzený.'));
  assert.ok(!instructions.includes('Pardon'));
});

test('optimistický režim: slyšená věta → oprava s omluvou, neslyšená → nová odpověď bez omluvy', async () => {
  const heard = setup('repair', true);
  await heard.respond('A', 'Termín je rezervovaný.', rejected);
  assert.equal(heard.softStops(), 1);
  assert.equal(heard.flushes(), 0);
  assert.ok(String(heard.creates()[0]!.response.instructions).includes('Pardon, udělala jsem chybu.'));

  const unheard = setup('repair', false);
  await unheard.respond('A', 'Termín je rezervovaný.', rejected);
  const instructions = String(unheard.creates()[0]!.response.instructions);
  assert.ok(instructions.includes('bez omluvy'));
  assert.ok(!instructions.includes('Pardon'));
});

for (const check of ['sentence', 'repair'] as const) {
  test(`${check}: zamítnutá i opravná odpověď → šablona předání, předání hovoru a mozek už nemluví`, async () => {
    const s = setup(check);
    await s.respond('A', 'Termín je rezervovaný.', rejected);
    await s.respond('R1', 'Přijedeme zítra v osm.', rejected);
    assert.equal(s.creates().length, 1, 'druhá oprava se nežádá');
    assert.deepEqual(s.phrases, ['Tohle vám řekne řemeslník sám.']);
    assert.equal(s.handOffs(), 1);
    assert.ok(s.logs.includes('repair_rejected_handoff'));
    const before = s.voiced.length;
    s.output.handle({ type: 'response.created', response: { id: 'C' } }, 0);
    s.output.handle({ type: 'response.output_text.delta', response_id: 'C', item_id: 'item-C', delta: 'Ještě něco.' }, 0);
    assert.ok(s.sent.some((event) => event.type === 'response.cancel' && event.response_id === 'C'));
    assert.equal(s.voiced.length, before);
  });
}

test('schválená opravná odpověď hovor nepředává', async () => {
  const s = setup('sentence');
  await s.respond('A', 'Termín je rezervovaný.', rejected);
  await s.respond('R1', 'Termín vám potvrdí řemeslník.', { allowed: true, reason: '' });
  assert.equal(s.handOffs(), 0);
  assert.deepEqual(s.voiced, ['Termín vám potvrdí řemeslník.']);
});

test('selhání soudce (check_failed) opravu ani předání nespustí', async () => {
  for (const check of ['sentence', 'repair'] as const) {
    const s = setup(check);
    judgeFails = true;
    await s.respond('A', 'Cena je pět set korun.', { allowed: true, reason: '' });
    assert.equal(s.creates().length, 0, check);
    assert.equal(s.handOffs(), 0, check);
  }
});

test('zamítnutá položka se po konci odpovědi smaže z historie Realtime', async () => {
  const s = setup('sentence');
  await s.respond('A', 'Termín je rezervovaný.', rejected);
  assert.ok(s.sent.some((event) => event.type === 'conversation.item.delete' && event.item_id === 'item-A'));
  assert.ok(s.logs.includes('rejected_history_item_deleted'));
});

test('skočení do řeči čekající opravu zahodí', async () => {
  const s = setup('sentence');
  s.output.handle({ type: 'response.created', response: { id: 'A' } }, 0);
  s.output.handle({ type: 'response.output_text.delta', response_id: 'A', item_id: 'item-A', delta: 'Termín je rezervovaný.' }, 0);
  s.output.handle({ type: 'response.output_text.done', response_id: 'A', item_id: 'item-A', text: 'Termín je rezervovaný.' }, 0);
  await setImmediate();
  verdicts.shift()?.(rejected);
  await setImmediate();
  s.output.bargeIn(1);
  s.output.handle({ type: 'response.done', response: { id: 'A', status: 'cancelled' } }, 0);
  await setImmediate();
  assert.equal(s.creates().length, 0);
  assert.equal(s.flushes(), 1);
});
