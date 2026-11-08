import { expect, it, vi } from 'vitest';
import { motion } from '@/ui/theme';
import { thoughtWords } from './thoughtWords';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

const { step, afterClause, afterSentence } = motion.thinking.word;
const START = 1000;

it('slova jdou po 250 ms, za čárkou o 450 ms a za tečkou o 900 ms později', () => {
  const words = thoughtWords('Jedna dva, tři čtyři. Pět', START, 0, true);

  expect(words.map(({ word }) => word)).toEqual(['Jedna', 'dva,', 'tři', 'čtyři.', 'Pět']);
  expect(words.map(({ at }) => at - START)).toEqual([0, step, 2 * step + afterClause, 3 * step + afterClause, 4 * step + afterClause + afterSentence]);
});

it('nový řádek začne po pauze v řeči, když ten dosavadní má aspoň tři slova', () => {
  const words = thoughtWords('Krátce, tohle je delší myšlenka. A konec', START, 0, true);

  expect(words.map(({ line }) => line)).toEqual([0, 0, 0, 0, 0, 1, 1]);
});

it('další myšlenka začíná od řádku, který dostala', () => {
  expect(thoughtWords('Jedna dva', START, 3, true).map(({ line }) => line)).toEqual([3, 3]);
});

it('s „Omezit pohyb“ jsou všechna slova vidět hned', () => {
  expect(thoughtWords('Jedna, dva. Tři', START, 0, false).map(({ at }) => at)).toEqual([START, START, START]);
});

it('značky Markdownu se nepřehrají a zalomení se počítá jako mezera', () => {
  expect(thoughtWords('**Tučně** první\n\ndruhá', START, 0, true).map(({ word }) => word)).toEqual(['Tučně', 'první', 'druhá']);
});
