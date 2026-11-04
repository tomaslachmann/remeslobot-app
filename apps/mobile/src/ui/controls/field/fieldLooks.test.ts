import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast } from '../../theme';
import { fieldAccessibility, fieldFrameStyle, fieldLooks, fieldState } from './fieldLooks';

it.each([
  [{ focused: false, value: '', error: null }, 'empty'],
  [{ focused: true, value: '', error: null }, 'focused'],
  [{ focused: true, value: 'frantisek.ha', error: undefined }, 'focused'],
  [{ focused: false, value: 'frantisek.hajek@seznam.cz', error: '' }, 'filled'],
  [{ focused: false, value: 'frantisek.hajek@', error: 'Chybí doména' }, 'error'],
  [{ focused: true, value: 'frantisek.hajek@', error: 'Chybí doména' }, 'error'],
] as const)('pole %o je ve stavu %s', (input, state) => {
  expect(fieldState(input)).toBe(state);
});

it('chyba se přečte čtečkou jako nápověda pole; bez chyby nápověda není', () => {
  expect(fieldAccessibility('E-mail', 'Chybí doména, třeba @seznam.cz')).toEqual({
    accessibilityLabel: 'E-mail',
    accessibilityHint: 'Chybí doména, třeba @seznam.cz',
  });
  expect(fieldAccessibility('E-mail', null)).toEqual({ accessibilityLabel: 'E-mail', accessibilityHint: undefined });
  expect(fieldAccessibility('E-mail', '')).toEqual({ accessibilityLabel: 'E-mail', accessibilityHint: undefined });
});

it('stavy mají okraje z návrhu: prázdné 1, aktivní a chyba 1.5, vyplněné bez okraje', () => {
  expect(fieldFrameStyle(fieldLooks.empty)).toEqual({ backgroundColor: colors.fill.paper, borderWidth: 1, borderColor: colors.line.control });
  expect(fieldFrameStyle(fieldLooks.focused)).toEqual({ backgroundColor: colors.fill.paper, borderWidth: 1.5, borderColor: colors.line.strong });
  expect(fieldFrameStyle(fieldLooks.filled)).toEqual({ backgroundColor: colors.fill.surfaceSoft, borderWidth: 0, borderColor: undefined });
  expect(fieldFrameStyle(fieldLooks.error)).toEqual({
    backgroundColor: colors.status.irreversible.background,
    borderWidth: 1.5,
    borderColor: colors.line.irreversible,
  });
});

it.each(Object.entries(fieldLooks))('hodnota i nápověda v poli %s mají kontrast aspoň 4.5 : 1', (_state, look) => {
  expect(contrastRatio(colors.text.ink, look.background)).toBeGreaterThanOrEqual(minimumTextContrast);
  expect(contrastRatio(look.placeholder, look.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});
