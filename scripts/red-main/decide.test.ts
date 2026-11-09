import { test } from 'node:test';
import assert from 'node:assert/strict';
import { decide, type RedRun } from './decide.ts';

const red: RedRun = {
  onMain: true,
  attempt: 2,
  failures: [{ test: 'a', file: 'tests/A.php', message: 'Failed' }],
  parent: 'success',
  alreadyReverted: false,
  pullRequest: 7,
};

test('druhé selhání testů nad zeleným předchůdcem PR vrátí', () => {
  assert.deepEqual(decide(red), { action: 'revert' });
});

test('první selhání se jen opakuje, i bez spadlých testů', () => {
  assert.deepEqual(decide({ ...red, attempt: 1 }), { action: 'rerun' });
  assert.deepEqual(decide({ ...red, attempt: 1, failures: [] }), { action: 'rerun' });
});

test('výpadek infrastruktury bez spadlých testů nic nevrací', () => {
  assert.equal(decide({ ...red, failures: [] }).action, 'none');
});

test('červený nebo neznámý předchůdce revert nespustí, jen upozorní', () => {
  assert.equal(decide({ ...red, parent: 'red' }).action, 'notify');
  assert.equal(decide({ ...red, parent: 'unknown' }).action, 'notify');
});

test('běh mimo main, už vrácený commit a commit bez PR nic nedělají', () => {
  assert.equal(decide({ ...red, onMain: false }).action, 'none');
  assert.equal(decide({ ...red, alreadyReverted: true }).action, 'none');
  assert.equal(decide({ ...red, pullRequest: null }).action, 'none');
});
