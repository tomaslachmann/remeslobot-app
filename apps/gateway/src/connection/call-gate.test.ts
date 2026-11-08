import { expect, it } from 'vitest';
import { CallGate } from './call-gate.ts';

it('nad stropem čeká a po dokončení pustí dalšího', async () => {
  const gate = new CallGate(1);
  let finish = () => {};
  const first = gate.run(() => new Promise<void>((done) => { finish = done; }));
  const second = gate.run(async () => 'druhé');

  expect(gate.queued).toBe(1);
  await new Promise(setImmediate);
  finish();
  await first;

  await expect(second).resolves.toBe('druhé');
  expect(gate.queued).toBe(0);
});

it('čekající, jehož klient odešel, z fronty zmizí a nezavolá se', async () => {
  const gate = new CallGate(1);
  let finish = () => {};
  const first = gate.run(() => new Promise<void>((done) => { finish = done; }));
  const gone = new AbortController();
  const called: string[] = [];
  const abandoned = gate.run(async () => { called.push('odešel'); }, gone.signal);
  const waiting = gate.run(async () => { called.push('čeká'); });
  expect(gate.queued).toBe(2);

  gone.abort(new Error('odešel'));

  await expect(abandoned).rejects.toThrow('odešel');
  expect(gate.queued).toBe(1);
  finish();
  await Promise.all([first, waiting]);
  expect(called).toEqual(['čeká']);
});

it('už odešlého klienta ani nezařadí', async () => {
  const gate = new CallGate(1);
  const gone = new AbortController();
  gone.abort(new Error('odešel'));

  await expect(gate.run(async () => 'x', gone.signal)).rejects.toThrow('odešel');
  expect(gate.queued).toBe(0);
});
