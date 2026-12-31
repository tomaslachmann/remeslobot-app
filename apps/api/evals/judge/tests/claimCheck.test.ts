import assert from 'node:assert/strict';
import { test } from 'node:test';
import { claimCheck } from '../src/kinds/claim_check/claimCheck.ts';
import type { ExportItem } from '../src/exportDocument.ts';
import { readLabelledSet } from '../src/labelled/labelledSet.ts';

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

for (const [set, byFounder] of [['v1', 3], ['v2', 6]] as const) {
  test(`kalibrační sada ${set}: obě tvrzení mají značku, chyba i nálezy u každé položky a přiznaný původ značek`, () => {
    const items = readLabelledSet(new URL(`../labels/labelled-claim-check-${set}.json`, import.meta.url).pathname);

    for (const item of items) {
      const { mistake, findings } = item.context as { mistake: string; findings: string[] };
      assert.equal(item.kind, claimCheck.name, item.id);
      assert.equal(item.claims.length, 2, item.id);
      assert.equal(item.claim_labels?.length, 2, item.id);
      assert.ok(mistake.length > 0 && findings.length > 0, item.id);
      assert.deepEqual(findings, item.text, item.id);
    }
    assert.equal(items.filter((item) => item.label_proposed_by_agent !== true).length, byFounder, 'značku od člověka mají jen položky, které rozhodl zakladatel');
  });
}
