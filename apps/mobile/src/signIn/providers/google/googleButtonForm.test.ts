import { expect, it } from 'vitest';
import { brandColors, outlineWidths } from '../../../ui/theme';
import { googleButtonForm, googleButtonSpec } from './googleButtonForm';
import { googleButtonLook, googleButtonLooks } from './googleButtonLooks';

it('ve výšce 44 má tlačítko přesně rozměry z pravidel Google pro iOS', () => {
  expect(googleButtonForm(44)).toEqual({
    height: 44,
    logo: 20,
    padding: { start: 16, end: 16 },
    gap: 12,
    label: { fontSize: 14, lineHeight: 20, fontWeight: '500' },
  });
});

it('ve výšce 52 zachová poměry z pravidel a zaokrouhlí na celé body', () => {
  expect(googleButtonForm(52)).toEqual({
    height: 52,
    logo: 24,
    padding: { start: 19, end: 19 },
    gap: 14,
    label: { fontSize: 17, lineHeight: 24, fontWeight: '500' },
  });
  expect(googleButtonSpec.height).toBe(44);
});

it('barvy jsou ze světlého tématu Google a stisk zesílí jen okraj, výplň zůstane bílá', () => {
  expect(googleButtonLooks.idle).toEqual({ background: brandColors.google.fill, outline: { line: brandColors.google.line, width: outlineWidths.idle } });
  expect(googleButtonLooks.pressed.background).toBe(brandColors.google.fill);
  expect(googleButtonLooks.pressed.outline.width).toBe(outlineWidths.pressed);
});

it.each([
  [{ pressed: false, busy: false }, 'idle'],
  [{ pressed: true, busy: false }, 'pressed'],
  [{ pressed: true, busy: true }, 'idle'],
] as const)('stav %o má vzhled %s', (state, look) => {
  expect(googleButtonLook(state)).toBe(googleButtonLooks[look]);
});
