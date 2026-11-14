import assert from 'node:assert/strict';
import { test } from 'node:test';
import { sentenceStream } from '../src/modes/realtime/output/check/sentence-stream.ts';

/** Delty → věty vydané během streamu a zbytek po konci odpovědi. */
function split(deltas: string[]): { sentences: string[]; rest: string } {
  const stream = sentenceStream();
  const sentences = deltas.flatMap((delta) => stream.push(delta));
  return { sentences, rest: stream.flush() };
}

const cases: { name: string; deltas: string[]; sentences: string[]; rest: string }[] = [
  { name: 'dvě věty v jedné deltě', deltas: ['Dobře. Podívám se. A'], sentences: ['Dobře. ', 'Podívám se. '], rest: 'A' },
  { name: 'věta rozdělená do víc delt', deltas: ['Podí', 'vám se', '. Mom', 'ent.'], sentences: ['Podívám se. '], rest: 'Moment.' },
  { name: 'poslední věta čeká na konec odpovědi', deltas: ['Dobře.'], sentences: [], rest: 'Dobře.' },
  { name: 'desetinné číslo a částka', deltas: ['Je to 3,5 metru a stojí 1 250 Kč. Dobře'], sentences: ['Je to 3,5 metru a stojí 1 250 Kč. '], rest: 'Dobře' },
  { name: 'datum s tečkami', deltas: ['Přijedu 20. 11. v osm. Pak'], sentences: ['Přijedu 20. 11. v osm. '], rest: 'Pak' },
  { name: 'řadová číslovka před velkým písmenem', deltas: ['Je to 3. Patro vlevo. Ano'], sentences: ['Je to 3. Patro vlevo. '], rest: 'Ano' },
  { name: 'zkratka uprostřed věty', deltas: ['Cena je např. 350 korun. Dál'], sentences: ['Cena je např. 350 korun. '], rest: 'Dál' },
  { name: 'otázka a zvolání', deltas: ['Opravdu? Ano! Tak'], sentences: ['Opravdu? ', 'Ano! '], rest: 'Tak' },
  { name: 'odstavec mezi větami', deltas: ['Dobře.\n\nNež se podívám, řekněte adresu.'], sentences: ['Dobře.\n\n'], rest: 'Než se podívám, řekněte adresu.' },
  // Známá mez knihovní segmentace: titul před jménem rozdělí. Soudce dostane oba úseky po sobě, nic se neztratí.
  { name: 'titul před jménem (mez ICU)', deltas: ['Volejte Ing. Novákovi. Děkuju'], sentences: ['Volejte Ing. ', 'Novákovi. '], rest: 'Děkuju' },
];

for (const { name, deltas, sentences, rest } of cases) {
  test(`dělení vět: ${name}`, () => assert.deepEqual(split(deltas), { sentences, rest }));
}

test('dělení nic neztratí: věty a zbytek dají původní text', () => {
  for (const { deltas } of cases) {
    const { sentences, rest } = split(deltas);
    assert.equal([...sentences, rest].join(''), deltas.join(''));
  }
});
