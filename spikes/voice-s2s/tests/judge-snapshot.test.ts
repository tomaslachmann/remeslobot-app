import { test } from 'node:test';
import assert from 'node:assert/strict';
import { setImmediate } from 'node:timers/promises';
import { checkedWriter, type Verdict } from '../src/modes/realtime/output/sentence-check.ts';
import type { JudgeContext } from '../src/modes/realtime/output/judge-context.ts';

function ctx(): JudgeContext {
  return { responseId: 'greet', phase: 'greeting', instructions: 'První pozdrav je správný.',
    profile: null, callerTurns: [], generatedAssistantTurns: [], toolResults: [] };
}

test('judge sees a snapshot captured at sentence boundary', async () => {
  const state = ctx();
  const snapshots: JudgeContext[] = [];
  const pcmText: string[] = [];
  const writer = checkedWriter({ write: s => pcmText.push(s), end() {}, cancel() {} },
    async (_s, _approved, _signal, snapshot) => {
      snapshots.push(snapshot);
      return { allowed: true, reason: '' };
    }, () => {}, () => {}, false, () => state);
  writer.write('Dobrý den. Pokračuji.');
  state.phase = 'conversation';
  state.toolResults.push({ callId: 'late', name: 'record_inquiry', arguments: {}, result: { ok: true }, recordedAt: 1 });
  writer.end();
  await writer.settled;
  assert.equal(snapshots[0]!.phase, 'greeting');
  assert.equal(snapshots[0]!.toolResults.length, 0);
  assert.deepEqual(pcmText, ['Dobrý den. ', 'Pokračuji.']);
});

test('late verdict after cancellation never reaches TTS or report', async () => {
  let decide!: (v: Verdict) => void;
  const text: string[] = [];
  const reported: unknown[] = [];
  const writer = checkedWriter({ write: s => text.push(s), end() {}, cancel() {} },
    () => new Promise(resolve => { decide = resolve; }), r => reported.push(r), () => {}, false, ctx);
  writer.write('Termín je rezervovaný.');
  writer.end();
  await setImmediate();
  writer.cancel();
  decide({ allowed: false, reason: 'Nepodložený termín.' });
  await writer.settled;
  assert.deepEqual(text, []);
  assert.deepEqual(reported, []);
});
