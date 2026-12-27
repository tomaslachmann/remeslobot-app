import type { SessionConfig } from '@remeslobot/contracts';
import { beforeEach, expect, it, vi } from 'vitest';
import { callJournal } from '../calls/journal.ts';
import type { BrainHandlers, BrainToolCall } from './brain.ts';
import { openBrain } from './session.ts';
import { fakeBrain } from './testing/fake.ts';

const config: Pick<SessionConfig, 'instructions' | 'tools'> = {
  instructions: 'tajné instrukce',
  tools: [{ name: 'create_enquiry', description: 'Založí poptávku.', parameters_schema: { type: 'object' }, executed_by: 'backend' }],
};
const call: BrainToolCall = { toolCallId: 'call-1', name: 'create_enquiry', input: { title: 'tajný název' } };
const spend = { input_tokens: 900, output_tokens: 40, cost_microusd: 5_200 };

const output = vi.spyOn(console, 'log').mockImplementation(() => {});
const logged = () => output.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);
beforeEach(() => { output.mockClear(); });

/** Otevřená relace a všechno, co se z ní dostalo k jádru, v pořadí. */
function connect() {
  const brain = fakeBrain();
  const seen: [keyof BrainHandlers, object?][] = [];
  const session = openBrain(brain.open, config, callJournal('+420777123456'), {
    speechStarted: (event) => { seen.push(['speechStarted', event]); },
    speechStopped: (event) => { seen.push(['speechStopped', event]); },
    callerTranscribed: (event) => { seen.push(['callerTranscribed', event]); },
    responseStarted: (event) => { seen.push(['responseStarted', event]); },
    textDelta: (event) => { seen.push(['textDelta', event]); },
    textFinished: (event) => { seen.push(['textFinished', event]); },
    responseFinished: (event) => { seen.push(['responseFinished', event]); },
    failed: () => { seen.push(['failed']); },
  });
  output.mockClear();

  return { brain, session, seen };
}

it('promluva a odpověď s nástrojem dojdou k jádru v pořadí a s id', () => {
  const { brain, seen } = connect();

  const heard = brain.hear('Chci podlahu.');
  const reply = brain.respond();
  reply.write('Podívám ');
  reply.write('se.');
  reply.finish([call], spend);

  const { responseId, itemId } = reply;
  expect(brain.config).toEqual(config);
  expect(seen).toEqual([
    ['speechStarted', { itemId: heard }],
    ['speechStopped', { itemId: heard }],
    ['callerTranscribed', { itemId: heard, text: 'Chci podlahu.' }],
    ['responseStarted', { responseId }],
    ['textDelta', { responseId, itemId, text: 'Podívám ' }],
    ['textDelta', { responseId, itemId, text: 'se.' }],
    ['textFinished', { responseId, itemId, text: 'Podívám se.' }],
    ['responseFinished', { responseId, status: 'completed', toolCalls: [call], spend }],
  ]);
});

it('promluva bez přepisu se neztratí', () => {
  const { brain, seen } = connect();

  const itemId = brain.hear(null);

  expect(seen.at(-1)).toEqual(['callerTranscribed', { itemId, text: null }]);
});

it('zdvojený konec odpovědi ani její pozdní text se nepředají a běžící odpověď nepoškodí', () => {
  const { brain, seen, session } = connect();
  const first = brain.respond();
  first.finish([], spend);
  const second = brain.respond();
  seen.length = 0;
  output.mockClear();

  const { responseId, itemId } = first;
  brain.events.responseFinished({ responseId, status: 'cancelled', spend });
  brain.events.responseStarted({ responseId });
  brain.events.textDelta({ responseId, itemId, text: 'pozdě' });
  brain.events.textFinished({ responseId, itemId, text: 'pozdě' });
  brain.events.responseStarted({ responseId: second.responseId });

  expect(seen).toEqual([]);
  // Útrata zdvojeného konce by se počítala dvakrát.
  expect(logged()).toEqual([]);
  session.cancelResponse(second.responseId);
  expect(seen).toEqual([['responseFinished', { responseId: second.responseId, status: 'cancelled', spend: null }]]);
});

it('volání nástroje se předá jednou, i když ho mozek zopakuje v téže nebo další odpovědi', () => {
  const { brain, seen } = connect();
  const other = { ...call, toolCallId: 'call-2' };

  brain.respond().finish([call, call]);
  brain.respond().finish([call, other]);

  const finished = seen.filter(([kind]) => kind === 'responseFinished').map(([, event]) => event);
  expect(finished).toMatchObject([{ toolCalls: [call] }, { toolCalls: [other] }]);
});

it('povely dojdou do relace a v historii zůstane jen to, co zaznělo', () => {
  const { brain, session } = connect();
  const pcm = Buffer.alloc(640);
  const heard = brain.hear('Kdy přijdete?');
  const cut = brain.respond();
  cut.write('Zítra. V osm.');
  const silent = brain.respond();
  silent.write('Nikdo neslyšel.');

  session.audio(pcm);
  session.createResponse();
  session.createResponse('Odpověz znovu.');
  session.returnToolResult('call-1', 'Hotovo.');
  session.truncateItem(cut.itemId, 'Zítra.');
  session.deleteItem(silent.itemId);

  expect(brain.audio).toEqual([pcm]);
  expect(brain.created).toEqual([{ instructions: undefined }, { instructions: 'Odpověz znovu.' }]);
  expect(brain.toolResults).toEqual([{ toolCallId: 'call-1', text: 'Hotovo.' }]);
  expect(brain.history).toEqual([
    { itemId: heard, role: 'caller', text: 'Kdy přijdete?' },
    { itemId: cut.itemId, role: 'assistant', text: 'Zítra.' },
  ]);
});

it('zrušení odpovědi, která mezitím doběhla, k poskytovateli nejde', () => {
  const { brain, session, seen } = connect();
  const reply = brain.respond();
  reply.finish();
  seen.length = 0;

  expect(() => session.cancelResponse(reply.responseId)).not.toThrow();
  expect(seen).toEqual([]);
});

/** Všechny povely i události, které mohou přijít po konci relace. */
function touchEverything({ brain, session }: ReturnType<typeof connect>, responseId: string, itemId: string) {
  session.audio(Buffer.alloc(640));
  session.createResponse();
  session.cancelResponse(responseId);
  session.returnToolResult('call-1', 'Hotovo.');
  session.truncateItem(itemId, '');
  session.deleteItem(itemId);
  brain.events.speechStarted({ itemId });
  brain.events.speechStopped({ itemId });
  brain.events.callerTranscribed({ itemId, text: 'pozdě' });
  brain.events.responseStarted({ responseId: 'pozdní' });
  brain.events.textDelta({ responseId, itemId, text: 'pozdě' });
  brain.events.textFinished({ responseId, itemId, text: 'pozdě' });
  brain.events.responseFinished({ responseId, status: 'completed', toolCalls: [call], spend });
  brain.events.failed();
}

it.each([
  { end: 'zavření', stop: ({ session }: ReturnType<typeof connect>) => session.close(), closed: true, last: [], log: [] },
  { end: 'pádu', stop: ({ brain }: ReturnType<typeof connect>) => brain.events.failed(), closed: false, last: [['failed']], log: ['brain_failed'] },
])('po $end relace nic neprojde ani tam, ani zpět', ({ stop, closed, last, log }) => {
  const connected = connect();
  const { brain, session, seen } = connected;
  const reply = brain.respond();
  reply.write('Zítra.');
  seen.length = 0;

  stop(connected);
  touchEverything(connected, reply.responseId, reply.itemId);
  session.close();

  expect(seen).toEqual(last);
  expect(logged().map(({ event }) => event)).toEqual(log);
  expect(brain.closed).toBe(closed);
  expect([brain.audio, brain.created, brain.cancelled, brain.toolResults]).toEqual([[], [], [], []]);
  expect(brain.history).toEqual([{ itemId: reply.itemId, role: 'assistant', text: 'Zítra.' }]);
});

it('deník má výsledek a útratu každé odpovědi, bez textů, argumentů a čísla volajícího', () => {
  const { brain, session } = connect();
  brain.hear('tajná promluva');
  const reply = brain.respond();
  reply.write('tajná odpověď');
  reply.finish([call], spend);
  session.cancelResponse(brain.respond().responseId);
  brain.events.failed();

  const journalId = expect.any(String);
  expect(logged()).toEqual([
    { level: 'info', event: 'brain_responded', journalId, outcome: 'completed', inputTokens: 900, outputTokens: 40, costMicrousd: 5_200 },
    { level: 'info', event: 'brain_responded', journalId, outcome: 'cancelled' },
    { level: 'error', event: 'brain_failed', journalId },
  ]);
  expect(output.mock.calls.flat().join()).not.toMatch(/tajn|777123456/);
});
