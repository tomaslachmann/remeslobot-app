import { expect, it } from 'vitest';
import { amountOf, decimalOf, ibanOf, percentOf } from './figures';

/* Částky, množství a sazby z API se jen zapíší, nic se nepočítá ani nezaokrouhluje (#1507). */

const spaced = (text: string) => text.replaceAll(' ', ' ');

it.each([
  [0, '0 Kč'],
  [35000, '350 Kč'],
  [1052800, '10 528 Kč'],
  [847050, '8 470,50 Kč'],
  [123456789, '1 234 567,89 Kč'],
  [-40, '\u22120,40 Kč'],
])('%i haléřů je „%s“', (hellers, text) => {
  expect(spaced(amountOf(hellers))).toBe(text);
});

it('neznámá měna zůstane kódem, ať se částka nevydává za koruny', () => {
  expect(spaced(amountOf(1000, 'EUR'))).toBe('10 EUR');
});

it('číslo se od měny ani uprostřed tisíců nezalomí', () => {
  expect(amountOf(1052800)).toBe('10 528 Kč');
});

it.each([
  ['24.000', '24'],
  ['12.500', '12,5'],
  ['0.125', '0,125'],
  ['1', '1'],
])('množství %s je „%s“', (value, text) => {
  expect(decimalOf(value)).toBe(text);
});

it.each(['', 'abc', '1,5', '1.'])('„%s“ není číslo z API', (value) => {
  expect(decimalOf(value)).toBeUndefined();
});

it.each([
  [2100, '21 %'],
  [1250, '12,5 %'],
  [1205, '12,05 %'],
  [0, '0 %'],
])('sazba %i bazických bodů je „%s“', (basisPoints, text) => {
  expect(spaced(percentOf(basisPoints))).toBe(text);
});

it('IBAN se zobrazí po čtyřech znacích a mezery ve vstupu se sjednotí', () => {
  expect(ibanOf('CZ6501000000000123456789')).toBe('CZ65 0100 0000 0001 2345 6789');
  expect(ibanOf('CZ65 0100 0000 0001 2345 67')).toBe('CZ65 0100 0000 0001 2345 67');
});
