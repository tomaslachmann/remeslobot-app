import { expect, it } from 'vitest';
import { codeCells, codeDigits } from './codeCells';

it.each([
  ['482', '482'],
  ['482 913', '482913'],
  ['4829131', '482913'],
  ['', ''],
  ['kód 12', '12'],
])('z „%s“ zůstanou číslice „%s“ (nejvýš šest)', (text, digits) => {
  expect(codeDigits(text, 6)).toBe(digits);
});

it('políčka nesou číslice a aktivní je první prázdné, jen s fokusem', () => {
  expect(codeCells('482', 6, true)).toEqual([
    { digit: '4', active: false },
    { digit: '8', active: false },
    { digit: '2', active: false },
    { digit: '', active: true },
    { digit: '', active: false },
    { digit: '', active: false },
  ]);
  expect(codeCells('482', 6, false).some((cell) => cell.active)).toBe(false);
});

it('plný kód nemá aktivní políčko, prázdný má aktivní první', () => {
  expect(codeCells('482913', 6, true).some((cell) => cell.active)).toBe(false);
  expect(codeCells('', 6, true)[0]).toEqual({ digit: '', active: true });
});
