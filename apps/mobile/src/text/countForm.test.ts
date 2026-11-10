import { expect, it } from 'vitest';
import { countForm } from './countForm';

const forms = { zero: 'zatím nic', one: 'položka', few: 'položky', many: 'položek' };

it.each([
  [0, 'zatím nic'],
  [1, '1 položka'],
  [2, '2 položky'],
  [4, '4 položky'],
  [5, '5 položek'],
  [14, '14 položek'],
])('počet %i řekne „%s“', (count, words) => {
  expect(countForm(count, forms)).toBe(words);
});
