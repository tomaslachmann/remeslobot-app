import assert from 'node:assert/strict';
import { test } from 'node:test';
import { farewellDone, FAREWELL_GAP_MS, HANGUP_TIMEOUT_MS } from '../src/call/farewell.ts';

const base = { requestedAt: 1_000, lastSpeechStart: 0, lastBusyAt: 1_000, busy: false };

test('zavěšení čeká, dokud rozloučení čeká na soudce nebo syntézu, i když zrovna nic nezní', () => {
  assert.equal(farewellDone({ ...base, now: 1_000 + FAREWELL_GAP_MS + 500, busy: true, lastBusyAt: 1_000 + FAREWELL_GAP_MS + 500 }), null);
});

test('první schválená věta dozněla, ale další ještě čeká: nezavěsit', () => {
  assert.equal(farewellDone({ ...base, now: 3_000, lastSpeechStart: 2_000, busy: true, lastBusyAt: 3_000 }), null);
});

test('rozloučení po žádosti doznělo a nic dalšího nečeká: zavěsit', () => {
  assert.equal(farewellDone({ ...base, now: 3_000, lastSpeechStart: 2_000, lastBusyAt: 2_900 }), 'spoke');
});

test('rozloučení zaznělo před žádostí: zavěsit po tichu, ne dřív', () => {
  assert.equal(farewellDone({ ...base, now: 1_000 + FAREWELL_GAP_MS - 100 }), null);
  assert.equal(farewellDone({ ...base, now: 1_000 + FAREWELL_GAP_MS + 100 }), 'spoke');
});

test('nejdéle po časovém limitu se zavěsí i bez rozloučení', () => {
  assert.equal(farewellDone({ ...base, now: 1_000 + HANGUP_TIMEOUT_MS + 1, busy: true, lastBusyAt: 1_000 + HANGUP_TIMEOUT_MS }), 'timeout');
});
