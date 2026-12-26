import { once } from 'node:events';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it, vi } from 'vitest';
import { developmentRecording } from '../recording/development.ts';
import { answer, cleanup, operator } from './testing/operator.ts';

const completed = { uuid: answer.uuid, status: 'completed' };
/** Jen časovače služby; HTTP a WebSocket testu jedou ve skutečném čase. */
const fakeTimers = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });

it('zopakované answer dostane tutéž jednorázovou cestu, po připojení médií už ne', async () => {
  const { post, open, connected, logs } = await operator();
  const first = await post('answer', answer);
  const actions = await first.json();
  expect(actions).toEqual([{ action: 'connect', endpoint: [{
    type: 'websocket', uri: expect.stringMatching(/^wss:\/\/voice\.example\.test\/media\//), 'content-type': 'audio/l16;rate=16000',
  }] }]);
  const repeated = await post('answer', answer);
  expect(repeated.status).toBe(200);
  expect(await repeated.json()).toEqual(actions);
  const uri = actions[0].endpoint[0].uri;
  await once(open(uri), 'open');
  await once(open(uri), 'error');
  expect(connected).toHaveBeenCalledTimes(1);
  expect((await post('answer', answer)).status).toBe(409);
  expect(logs().filter(({ event }) => event === 'call_started')).toHaveLength(1);
});

it('konec hlásí až operátor: jednou, zavře média a neplatný podpis ho nezpůsobí', async () => {
  const { send, post, connect, logs } = await operator();
  const { media, socket, ended } = await connect();
  expect((await send('event', JSON.stringify(completed), '')).status).toBe(401);
  expect(ended).not.toHaveBeenCalled();
  const closed = once(socket, 'close');
  await post('event', completed);
  await post('event', completed);
  expect(ended).toHaveBeenCalledTimes(1);
  await closed;
  await vi.waitFor(() => expect(media.signal.aborted).toBe(true));
  expect(logs().map(({ event, phase }) => phase ?? event)).toEqual(['call_started', 'phone_webhook_rejected', 'completed', 'call_ended']);
  expect(JSON.stringify(logs())).not.toContain(answer.from);
  expect(JSON.stringify(logs())).not.toContain(answer.uuid);
});

it('zavřená média hovor neukončí, výsledek od operátora se zapíše', async () => {
  const { post, connect, logs } = await operator();
  const { call, media, socket, ended } = await connect();
  socket.close();
  await once(media.signal, 'abort');
  // Vonage tím hlásí jen zavřený WebSocket.
  await post('event', { uuid: answer.uuid, status: 'disconnected' });
  expect(ended).not.toHaveBeenCalled();
  vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 204 })));
  await call.transfer('420777555666');
  await post('event', completed);
  expect(ended).toHaveBeenCalledTimes(1);
  expect(logs().map(({ event, phase }) => phase ?? event)).toEqual(['call_started', 'media_closed', 'completed', 'call_ended']);
});

it('chyba automatu zavře jen média, hovor čeká na konec od operátora', async () => {
  const { post, connect, connected, logs } = await operator();
  connected.mockRejectedValueOnce(new Error('tajné'));
  const { socket, media, ended } = await connect();
  const [code] = await once(socket, 'close');
  expect(code).toBe(1011);
  expect(media.signal.aborted).toBe(true);
  expect(ended).not.toHaveBeenCalled();
  await post('event', completed);
  expect(ended).toHaveBeenCalledTimes(1);
  expect(logs().map(({ event, phase }) => phase ?? event)).toEqual(['call_started', 'call_media_failed', 'media_closed', 'completed', 'call_ended']);
  expect(JSON.stringify(logs())).not.toContain('tajné');
});

it('nedoručený konec nahradí po zavření médií až pojistka delší než nejdelší hovor', async () => {
  fakeTimers();
  const { connect } = await operator();
  const { media, socket, ended } = await connect();
  vi.advanceTimersByTime(3 * 3_600_000);
  expect(ended).not.toHaveBeenCalled();
  socket.close();
  await once(media.signal, 'abort');
  vi.advanceTimersByTime(2 * 3_600_000);
  expect(ended).not.toHaveBeenCalled();
  vi.advanceTimersByTime(600_000);
  expect(ended).toHaveBeenCalledTimes(1);
});

it('po konci hovoru nejde otevřít média ani přehrát answer, dokud platí jeho podpis', async () => {
  fakeTimers();
  const { post, open, connected } = await operator();
  const actions = await (await post('answer', answer)).json();
  await post('event', completed);
  expect((await post('answer', answer)).status).toBe(409);
  // Nejstarší přijatelný podpis je z budoucnosti o 30 s a platí 300 s.
  vi.advanceTimersByTime(330_000);
  expect((await post('answer', answer)).status).toBe(409);
  vi.advanceTimersByTime(1_000);
  expect((await post('answer', answer)).status).toBe(200);
  await once(open(actions[0].endpoint[0].uri), 'error');
  expect(connected).not.toHaveBeenCalled();
});

it('média otevřená po konci hovoru hned zavře', async () => {
  const { post, open, connected } = await operator();
  const actions = await (await post('answer', answer)).json();
  await post('event', completed);
  await once(open(actions[0].endpoint[0].uri), 'close');
  expect(connected).not.toHaveBeenCalled();
});

it('hovor bez připojených médií po minutě zapomene a cestu znovu nevydá', async () => {
  fakeTimers();
  const { post, logs } = await operator();
  await post('answer', answer);
  vi.advanceTimersByTime(60_000);
  expect(logs().at(-1).event).toBe('call_ended');
  expect((await post('answer', answer)).status).toBe(409);
});

it('tělo nad 32 kB odmítne ještě před podpisem', async () => {
  const { send } = await operator();
  const padded = (size: number) => JSON.stringify(answer).padEnd(size);
  expect((await send('answer', padded(32_769), 'Bearer x.y.z')).status).toBe(413);
  expect((await send('answer', padded(32_768))).status).toBe(200);
});

it('nahrávání vyžaduje výslovný vývojový režim, upozorní a uloží jen místní stopy', async () => {
  expect(developmentRecording({})).toBeUndefined();
  for (const NODE_ENV of ['production', 'test', '']) {
    expect(() => developmentRecording({ NODE_ENV, VOICE_RECORD_CALLS: 'true' })).toThrow('VOICE_RECORD_CALLS');
  }
  const dir = mkdtempSync(join(tmpdir(), 'record-'));
  cleanup.push(() => rmSync(dir, { recursive: true, force: true }));
  const { post, open, connected } = await operator({
    record: developmentRecording({ NODE_ENV: 'development', VOICE_RECORD_CALLS: 'true' }, dir),
  });
  const actions = await (await post('answer', answer)).json();
  expect(actions.map((a: { action: string }) => a.action)).toEqual(['talk', 'connect']);
  expect(actions[0].text).toContain('nahrává');
  const socket = open(actions[1].endpoint[0].uri);
  await once(socket, 'open');
  const [, media] = connected.mock.calls[0]!;
  socket.send(Buffer.alloc(640, 1));
  media.outbound.writer('test').write({ kind: 'audio', responseId: 'test', segmentId: 1, pcm: Buffer.alloc(640, 2) });
  await once(socket, 'message');
  socket.close();
  await once(socket, 'close');
  await vi.waitFor(() => {
    const files = readdirSync(dir).sort();
    expect(files).toHaveLength(2);
    expect(files.map((file) => readFileSync(join(dir, file)))).toEqual([Buffer.alloc(640, 1), Buffer.alloc(640, 2)]);
  });
});
