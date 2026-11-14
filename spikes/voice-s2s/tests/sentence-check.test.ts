import { test } from 'node:test';
import assert from 'node:assert/strict';
import { setImmediate } from 'node:timers/promises';
import { checkedWriter, type Verdict } from '../src/modes/realtime/output/sentence-check.ts';

function sink() { const text: string[] = []; return { text, write: (s: string) => { text.push(s); }, end() {}, cancel() {} }; }
test('blocking mode releases only approved sentences and checks cumulative prefix', async () => {
  const output = sink(); const prefixes: string[] = [];
  const writer = checkedWriter(output, async (s, prefix) => { prefixes.push(prefix); return { allowed: !s.includes('500'), reason: 'price' }; }, () => {}, () => {});
  writer.write('Dobrý den. Cena je 500 Kč. Nashledanou!'); writer.end();
  assert.equal(output.text.length, 0);
  await setImmediate();
  assert.deepEqual(output.text, ['Dobrý den. ']);
  assert.deepEqual(prefixes, ['', 'Dobrý den. ']);
});
test('optimistic mode speaks immediately, reports rejection, does not duplicate text', async () => {
  const output = sink(); const reports: unknown[] = [];
  const writer = checkedWriter(output, async () => ({ allowed: false, reason: 'unsupported' }), r => reports.push(r), () => {}, true);
  writer.write('Termín je potvrzený.'); writer.end(); writer.end();
  assert.deepEqual(output.text, ['Termín je potvrzený.']);
  await setImmediate(); assert.equal(reports.length, 1);
});
test('barge-in discards late judge result even if checker ignores abort', async () => {
  const output = sink(); let resolve!: (v: Verdict) => void; const reports: unknown[] = [];
  const writer = checkedWriter(output, () => new Promise(r => { resolve = r; }), r => reports.push(r), () => {});
  writer.write('Dobrý den.'); writer.end(); await setImmediate(); writer.cancel();
  resolve({ allowed: true, reason: '' }); await setImmediate();
  assert.deepEqual(output.text, []); assert.deepEqual(reports, []);
});
test('checker failure fails closed', async () => {
  const output = sink(); const reports: any[] = [];
  const writer = checkedWriter(output, async () => { throw Error('timeout'); }, r => reports.push(r), () => {});
  writer.write('Cena je 500 Kč.'); writer.end(); await setImmediate();
  assert.deepEqual(output.text, []); assert.equal(reports[0].reason, 'check_failed');
});
