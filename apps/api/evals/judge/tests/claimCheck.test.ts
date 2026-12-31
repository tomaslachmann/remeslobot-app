import assert from 'node:assert/strict';
import { test } from 'node:test';
import { claimCheck } from '../src/kinds/claim_check/claimCheck.ts';
import type { ExportItem } from '../src/exportDocument.ts';

const CLAIMS = ['Nálezy pojmenovaly chybu odpovědi.', 'Oprava podle nálezů chybu odstraní.'];
const holds = { verdict: 'holds', reason: 'Ano.' };
const fails = { verdict: 'fails', reason: 'Ne.' };

test('každá otázka má vlastní verdikt u svého tvrzení', () => {
  assert.deepEqual(claimCheck.read(CLAIMS, { identified: holds, usable: fails })?.verdicts, [
    { claim: CLAIMS[0], ...holds },
    { claim: CLAIMS[1], ...fails },
  ]);
  assert.deepEqual(claimCheck.read(CLAIMS, { identified: fails, usable: holds })?.verdicts.map((given) => given.verdict), ['fails', 'holds']);
});

test('odpověď bez obou platných verdiktů se nedá přečíst', () => {
  for (const answer of [null, {}, { identified: holds }, { usable: holds }, { identified: holds, usable: { verdict: 'asi', reason: '' } }]) {
    assert.equal(claimCheck.read(CLAIMS, answer), null);
  }
  assert.equal(claimCheck.read([CLAIMS[0]!], { identified: holds, usable: holds }), null);
});

test('soudce dostane kontext položky celý', () => {
  const context = { mistake: 'Cena není doložená.', findings: ['„850 Kč“: nemá oporu'], reply: 'Stojí to 850 Kč.' };

  assert.deepEqual(claimCheck.vars({ context } as unknown as ExportItem), { judge_input: JSON.stringify(context) });
});
