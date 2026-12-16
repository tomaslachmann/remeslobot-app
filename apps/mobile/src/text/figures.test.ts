import { expect, it } from 'vitest';
import { amountOf, decimalOf, hellersOf, ibanOf, percentOf, plainAmountOf, quantityFrom } from './figures';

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

it.each([
  [35000, '350'],
  [125050, '1250,5'],
  [35005, '350,05'],
  [99, '0,99'],
])('částka %i haléřů se do pole zapíše jako „%s“', (hellers, text) => {
  expect(plainAmountOf(hellers)).toBe(text);
});

it.each([
  ['350', 35000],
  ['1 250,5', 125050],
  ['350.05', 35005],
  ['0,99', 99],
])('cena „%s“ se přečte jako %i haléřů', (text, hellers) => {
  expect(hellersOf(text)).toBe(hellers);
});

it.each(['', 'abc', '12,345', '-5', '1,2,3', '12 Kč'])('cena „%s“ není číslo, které jde poslat', (text) => {
  expect(hellersOf(text)).toBeUndefined();
});

it.each([
  ['24', '24'],
  ['12,5', '12.5'],
  ['0,125', '0.125'],
  ['0.125', '0.125'],
  ['1,500', '1.500'],
])('množství „%s“ jde na server jako „%s“', (text, sent) => {
  expect(quantityFrom(text)).toBe(sent);
});

it.each(['', 'x', '1,2345', '-1', '0', '0,000', '1.500', '12.500'])('množství „%s“ se nepošle', (text) => {
  expect(quantityFrom(text)).toBeUndefined();
});

it('každá částka v haléřích se po zápisu do pole přečte zpět stejná, i velká', () => {
  for (const hellers of [...Array.from({ length: 101 }, (_, index) => index), 35010, 125050, 99999999, Number.MAX_SAFE_INTEGER - 99]) {
    expect(hellersOf(plainAmountOf(hellers))).toBe(hellers);
  }
  expect(hellersOf('99999999999999999')).toBeUndefined();
});
