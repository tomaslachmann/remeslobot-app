import type { CallerUtterance, CallToolRequest, EndCallRequest, OpenCallRequest, SpokenReply } from '@remeslobot/contracts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { phoneBackend } from './client.ts';
import { PHONE_LIMITS, type PhoneLimits } from './limits.ts';
import { signedHeaders } from './signature.ts';
import { example, readContract } from './testing/contract.ts';
import { fakeLaravel, secret, type Reply } from './testing/laravel.ts';

const output = vi.spyOn(console, 'log').mockImplementation(() => {});
const logged = () => output.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);
const close: (() => void)[] = [];
beforeEach(() => { output.mockClear(); });
afterEach(() => {
  close.splice(0).forEach((stop) => stop());
  vi.mocked(Date.now).mockRestore?.();
});

const quick = { attemptMs: 2_000, waitsMs: [0, 1, 1] };
const limits: PhoneLimits = { open_call: quick, call_tool: quick, utterance: quick, reply: quick, end_call: quick };

async function backend(replies: Reply[], changes: Partial<PhoneLimits> = {}, key = secret) {
  const laravel = await fakeLaravel(...replies);
  close.push(laravel.close);

  return { client: phoneBackend(laravel.url, key, { ...limits, ...changes }), received: laravel.received };
}

const call = example<OpenCallRequest>('open-call', 'request');
const toolCall = example<CallToolRequest>('call-tool', 'request');
const utterance = example<CallerUtterance>('transcript', 'utterance');
const reply = example<SpokenReply>('transcript', 'reply');
const end = example<EndCallRequest>('end-call', 'request');
const toolResult = example('call-tool', 'response');
const recorded = example('transcript', 'recorded');

type Client = ReturnType<typeof phoneBackend>;
const requests = [
  { request: 'open_call', path: '', body: call, status: 200, answer: example('open-call', 'answered'), send: (client: Client) => client.openCall(call) },
  { request: 'call_tool', path: '/hovor-1/tools/create_enquiry', body: toolCall, status: 200, answer: toolResult, send: (client: Client) => client.callTool('hovor-1', 'create_enquiry', toolCall) },
  { request: 'utterance', path: '/hovor-1/utterances', body: utterance, status: 200, answer: recorded, send: (client: Client) => client.recordUtterance('hovor-1', utterance) },
  { request: 'reply', path: '/hovor-1/sentences', body: reply, status: 200, answer: recorded, send: (client: Client) => client.recordReply('hovor-1', reply) },
  { request: 'end_call', path: '/hovor-1/end', body: end, status: 204, answer: undefined, send: (client: Client) => client.endCall('hovor-1', end) },
] as const;

it('podpis odpovídá vektorům kontraktu', () => {
  const { vectors } = readContract('signatures/voice-request.json') as {
    vectors: { timestamp: string; path: string; body: string; signature: string }[];
  };

  for (const { timestamp, path, body, signature } of vectors) {
    vi.spyOn(Date, 'now').mockReturnValue(Number(timestamp) * 1000 + 999);
    expect(signedHeaders(secret, path, body)).toEqual({ 'X-Voice-Timestamp': timestamp, 'X-Voice-Signature': signature });
  }
  expect(vectors).toHaveLength(4);
});

it.each(requests)('$request: podepsaný požadavek podle kontraktu a ověřená odpověď', async ({ path, body, status, answer, send }) => {
  const { client, received } = await backend([{ status, body: answer }]);

  expect(await send(client)).toEqual({ ok: true, value: answer });
  expect(received.map((sent) => [sent.path, JSON.parse(sent.body)])).toEqual([[`/internal/phone/calls${path}`, body]]);
  expect(logged()).toEqual([]);
});

it.each(requests)('$request: po 5xx a spadlém spojení opakuje totéž tělo s novým podpisem', async ({ request, status, answer, send }) => {
  let now = 1_795_093_200_000;
  vi.spyOn(Date, 'now').mockImplementation(() => now += 1000);
  const { client, received } = await backend([{ status: 503 }, 'drop', { status, body: answer }], { [request]: quick });

  expect(await send(client)).toEqual({ ok: true, value: answer });
  expect(received).toHaveLength(3);
  expect(new Set(received.map(({ body }) => body)).size).toBe(1);
  expect(new Set(received.map(({ timestamp }) => timestamp)).size).toBe(3);
  expect(new Set(received.map(({ signature }) => signature)).size).toBe(3);
});

it.each(requests)('$request: nedostupný Laravel vzdá po posledním pokusu', async ({ request, send }) => {
  const { client, received } = await backend([{ status: 500, body: { message: 'tajné' } }]);

  expect(await send(client)).toEqual({ ok: false, failure: 'unavailable' });
  expect(received).toHaveLength(3);
  expect(logged()).toEqual([{ level: 'error', event: 'phone_request_failed', callId: 'hovor-1', request, failure: 'unavailable', status: 500 }]);
});

it.each(requests)('$request: každý druh má vlastní časový limit a vypršení opakuje', async ({ request, send }) => {
  const { client, received } = await backend(['hang'], { [request]: { attemptMs: 40, waitsMs: [0, 1] } });
  const started = performance.now();

  expect(await send(client)).toEqual({ ok: false, failure: 'unavailable' });
  expect(performance.now() - started).toBeLessThan(1_500);
  expect(received).toHaveLength(2);
  expect(logged()).toEqual([{ level: 'error', event: 'phone_request_failed', callId: 'hovor-1', request, failure: 'unavailable' }]);
});

it('časový limit platí i pro zaseknuté tělo odpovědi a opakování hovor zachrání', async () => {
  const { client, received } = await backend([{ stuck: 200 }, { status: 200, body: toolResult }], { call_tool: { attemptMs: 200, waitsMs: [0, 1] } });

  expect(await client.callTool('hovor-1', 'create_enquiry', toolCall)).toEqual({ ok: true, value: toolResult });
  expect(received).toHaveLength(2);
});

it('odmítnutí se zaseknutým tělem se neopakuje a stav zůstane', async () => {
  const { client, received } = await backend([{ stuck: 422 }], { call_tool: { attemptMs: 200, waitsMs: [0, 1] } });

  expect(await client.callTool('hovor-1', 'create_enquiry', toolCall)).toEqual({ ok: false, failure: 'rejected' });
  expect(received).toHaveLength(1);
  expect(logged()).toMatchObject([{ failure: 'rejected', status: 422 }]);
});

it('výchozí limity: volající čeká i s opakováním nejdéle 5,25 s, zápis a konec hovoru smí déle', () => {
  const longest = Object.fromEntries(Object.entries(PHONE_LIMITS).map(([request, { attemptMs, waitsMs }]) =>
    [request, waitsMs.reduce((sum, wait) => sum + wait + attemptMs, 0)]));

  expect(longest).toEqual({ open_call: 5_250, call_tool: 5_250, utterance: 16_250, reply: 16_250, end_call: 31_250 });
});

it('spadlé spojení posledního pokusu nenese stav z předchozího', async () => {
  const { client } = await backend([{ status: 503 }, 'drop'], { call_tool: { attemptMs: 2_000, waitsMs: [0, 1] } });

  expect(await client.callTool('hovor-1', 'create_enquiry', toolCall)).toEqual({ ok: false, failure: 'unavailable' });
  expect(logged()[0]).not.toHaveProperty('status');
});

it.each([
  { status: 404, body: example('error', 'not_found'), code: 'unknown_call' },
  { status: 422, body: example('error', 'unprocessable'), code: 'invalid_request' },
  { status: 400, body: { code: 'tajné', message: 'tajné' }, code: undefined },
  { status: 404, body: '<html>tajné</html>', code: undefined },
])('odmítnutí $status ($code) se neopakuje', async ({ status, body, code }) => {
  const { client, received } = await backend([{ status, body }]);

  expect(await client.recordUtterance('hovor-1', utterance)).toEqual({ ok: false, failure: 'rejected', code });
  expect(received).toHaveLength(1);
  expect(logged()).toEqual([JSON.parse(JSON.stringify(
    { level: 'error', event: 'phone_request_failed', callId: 'hovor-1', request: 'utterance', failure: 'rejected', code, status },
  ))]);
});

it('jiné tajemství Laravel odmítne 401 a klient neopakuje', async () => {
  const { client, received } = await backend([{ status: 200, body: toolResult }], {}, 'x'.repeat(32));

  expect(await client.callTool('hovor-1', 'create_enquiry', toolCall)).toEqual({ ok: false, failure: 'rejected', code: 'invalid_signature' });
  expect(received).toHaveLength(1);
});

it.each<{ name: string; answer: Reply }>([
  { name: 'cizí tvar', answer: { status: 200, body: { text: 'Hotovo.' } } },
  { name: 'není JSON', answer: { status: 200, body: 'Hotovo.' } },
  { name: 'prázdné tělo', answer: { status: 200 } },
  { name: 'jiný úspěšný stav', answer: { status: 201, body: toolResult } },
])('odpověď mimo kontrakt je chyba, ne tichý úspěch, a neopakuje se: $name', async ({ answer }) => {
  const { client, received } = await backend([answer]);

  expect(await client.callTool('hovor-1', 'create_enquiry', toolCall)).toEqual({ ok: false, failure: 'invalid_response' });
  expect(received).toHaveLength(1);
  expect(logged()).toMatchObject([{ failure: 'invalid_response', request: 'call_tool' }]);
});

it('konec hovoru bere jen 204', async () => {
  const { client } = await backend([{ status: 200 }]);

  expect(await client.endCall('hovor-1', end)).toEqual({ ok: false, failure: 'invalid_response' });
});

it('hovor, který se nemá přebírat, i číslo bez firmy jsou answer: false; chybné nastavení je v logu', async () => {
  const declined = await backend([{ status: 200, body: { answer: false } }]);
  expect(await declined.client.openCall(call)).toEqual({ ok: true, value: { answer: false } });
  expect(logged()).toEqual([]);

  const unknown = await backend([{ status: 422, body: example('error', 'unprocessable', 1) }]);
  expect(await unknown.client.openCall(call)).toEqual({ ok: true, value: { answer: false } });
  expect(unknown.received).toHaveLength(1);
  expect(logged()).toMatchObject([{ level: 'error', request: 'open_call', status: 422, code: 'unknown_number' }]);
});

it('jiné odmítnutí začátku hovoru není answer: false, aby se spustila záloha', async () => {
  const { client } = await backend([{ status: 422, body: example('error', 'unprocessable') }]);

  expect(await client.openCall(call)).toEqual({ ok: false, failure: 'rejected', code: 'invalid_request' });
});

it('vymyšlený název nástroje ani vadné ID hovoru neodejdou na jinou cestu', async () => {
  const { client, received } = await backend([{ status: 200, body: toolResult }]);
  const refused = { ok: false, failure: 'rejected', code: 'invalid_request' };

  for (const name of ['..', '../end', 'a?b', 'Create', '']) expect(await client.callTool('hovor-1', name, toolCall)).toEqual(refused);
  for (const id of ['..', '+420777123456', '']) expect(await client.endCall(id, end)).toEqual(refused);
  expect(await client.openCall({ ...call, call_id: 'a/b' })).toEqual(refused);
  expect(received).toEqual([]);
  expect(output.mock.calls.flat().join()).not.toMatch(/420777|\.\.|a\/b/);
});

it('v logu není nic z obsahu hovoru, ani když Laravel obsah vrátí v chybě', async () => {
  for (const { body, send } of requests) {
    for (const status of [200, 422, 500]) {
      const { client } = await backend([{ status, body: { ...body, code: '+420777123456' } }]);
      await send(client);
    }
  }

  const allowed = ['level', 'event', 'request', 'callId', 'failure', 'status'];
  expect(logged()).toHaveLength(15);
  expect(logged().flatMap(Object.keys).filter((key) => !allowed.includes(key))).toEqual([]);
  expect(output.mock.calls.flat().join()).not.toMatch(/420|podlah|Pardon|Termín|Přepojuji|volani-1/i);
});

it('vadná adresa ani krátké tajemství klienta nevytvoří a chyba tajemství neukáže', () => {
  expect(() => phoneBackend('vadná-adresa', secret)).toThrow('Invalid URL');
  expect(() => phoneBackend('http://api.test/api', 'a'.repeat(31))).toThrow(/^Tajemství podpisu telefonu musí mít alespoň 32 znaků\.$/);
});
