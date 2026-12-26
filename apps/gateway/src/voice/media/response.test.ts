import { setTimeout as delay } from 'node:timers/promises';
import { expect, it, vi } from 'vitest';
import type { SpeechRequest } from '../synthesis/speech.ts';
import { Outbound } from './outbound.ts';
import { callResponse } from './response.ts';

const second = Buffer.alloc(48_000, 1);
const voice = { voice: 'Hlas', language: 'cs-CZ', model: 'test' };

/** Poskytovatel, který větu „dlouhá“ po první vteřině zvuku drží otevřenou, dokud ho signál nezruší. */
function setup() {
  const requests: SpeechRequest[] = [];
  const outbound = new Outbound(vi.fn());
  const response = callResponse(outbound, 'a', async function* (request) {
    requests.push(request);
    yield request.text === 'krátká' ? Buffer.alloc(960) : second;
    if (request.text === 'chyba') throw new Error('poskytovatel');
    if (request.text === 'dlouhá') await delay(60_000, undefined, { signal: request.signal });
  }, { speech: vi.fn() }, voice);
  return { requests, outbound, response };
}

it.each(['clear', 'close'] as const)('%s zruší rozběhnutou syntézu a další věty se nevyrobí', async (action) => {
  const { requests, outbound, response } = setup();
  void response.write('dlouhá');
  void response.write('druhá');
  const done = response.end();
  await vi.waitFor(() => expect(requests).toHaveLength(1));
  outbound[action]();
  expect(requests[0]!.signal.aborted).toBe(true);
  await done;
  await expect(response.write('schválená pozdě')).resolves.toBeUndefined();
  expect(requests).toHaveLength(1);
});

it('oprava nechá vyrobit hraný úsek a další už ne', async () => {
  const { requests, outbound, response } = setup();
  void response.write('první');
  void response.write('dlouhá');
  void response.write('třetí');
  const done = response.end();
  await vi.waitFor(() => expect(requests).toHaveLength(2));
  await delay(5);
  const stop = outbound.stopAtSegmentEnd('a');
  expect(requests[0]!.signal.aborted).toBe(true);
  await done;
  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 1000 });
  expect(outbound.played('a', 1)).toBe('response');
  expect(requests).toHaveLength(2);
});

it('oprava uprostřed syntézy hraného úseku ho nechá dopsat', async () => {
  const requests: string[] = [];
  const outbound = new Outbound(vi.fn());
  let finish = () => {};
  const response = callResponse(outbound, 'a', async function* ({ text }) {
    requests.push(text);
    yield Buffer.alloc(960);
    await new Promise<void>((done) => { finish = done; });
    yield Buffer.alloc(960);
  }, { speech: vi.fn() }, voice);
  void response.write('první');
  void response.write('druhá');
  await delay(5);
  const stop = outbound.stopAtSegmentEnd('a');
  finish();
  await response.end();
  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 0 });
  expect(requests).toEqual(['první']);
});

it('zastavení po celé odpovědi hlásí already_sent, v mezeře mezi větami ne', async () => {
  const whole = setup();
  void whole.response.write('krátká');
  await whole.response.end();
  await vi.waitFor(() => expect(whole.outbound.played('a', 1)).toBe('response'));
  expect(await whole.outbound.stopAtSegmentEnd('a')).toMatchObject({ boundary: 'already_sent' });

  const gap = setup();
  await gap.response.write('krátká');
  await vi.waitFor(() => expect(gap.outbound.played('a', 1)).toBe('response'));
  expect(await gap.outbound.stopAtSegmentEnd('a')).toMatchObject({ boundary: 'segment_end' });
});

it('selhání syntézy uprostřed hraného úseku ukončí čekající zastavení i bez zásahu volajícího', async () => {
  const outbound = new Outbound(vi.fn());
  let fail = () => {};
  const response = callResponse(outbound, 'a', async function* () {
    yield Buffer.alloc(960);
    await new Promise<void>((_, reject) => { fail = () => reject(new Error('poskytovatel')); });
  }, { speech: vi.fn() }, voice);
  void response.write('první');
  await delay(5);
  const stop = outbound.stopAtSegmentEnd('a');
  fail();
  expect(await stop).toEqual({ boundary: 'interrupted', audioStarted: true, droppedMs: 0 });
  await expect(response.end()).rejects.toThrow('poskytovatel');
});
