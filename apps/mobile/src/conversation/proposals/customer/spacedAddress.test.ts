import { expect, it } from 'vitest';
import { spacedAddress } from './spacedAddress';

it('číslo se rozdělí do skupin po třech, aby se řádek lámal mezi nimi', () => {
  expect(spacedAddress('+420602722777')).toBe('+420 602 722 777');
  expect(spacedAddress('+4206027')).toBe('+420 602 7');
});

it('e-mail a už rozdělené číslo zůstanou beze změny', () => {
  expect(spacedAddress('jana@example.cz')).toBe('jana@example.cz');
  expect(spacedAddress('+420 602 722 777')).toBe('+420 602 722 777');
});
