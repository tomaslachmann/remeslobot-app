import { expect, it } from 'vitest';
import { part } from '@/conversation/blocks/stories/blockSamples';
import { weekBars } from './weekBars';

it('sloupce mají aspoň pracovní den 7:00 až 17:00 a pruh je podíl jeho výšky', () => {
  const morning = part('Svoboda', '2026-10-30T07:00', '2026-10-30T12:00');

  expect(weekBars([morning])(morning)).toMatchObject({ top: 0, height: 0.5, look: 'agreed' });
});

it('rozpětí se roztáhne na celé hodiny kolem nejdřívějšího začátku a nejpozdějšího konce', () => {
  const early = part('Svoboda', '2026-10-30T05:30', '2026-10-30T07:00');
  const late = part('Horáková', '2026-10-30T17:00', '2026-10-30T19:00', { state: 'awaiting_customer' });
  const bar = weekBars([early, late]);

  expect(bar(early)).toMatchObject({ top: 0.5 / 14, height: 1.5 / 14 });
  expect(bar(late)).toMatchObject({ top: 12 / 14, height: 2 / 14, look: 'proposed' });
});

it('krátký termín je pořád vidět a nevyjede ze sloupce; část do půlnoci končí koncem dne', () => {
  const short = part('Svoboda', '2026-10-30T16:55', '2026-10-30T17:00');
  const night = part('Svoboda', '2026-10-30T22:00', '2026-10-31T00:00');

  expect(weekBars([short])(short)).toMatchObject({ height: 0.08, top: 0.92 });
  expect(weekBars([night])(night)).toMatchObject({ top: 15 / 17, height: 2 / 17 });
});
