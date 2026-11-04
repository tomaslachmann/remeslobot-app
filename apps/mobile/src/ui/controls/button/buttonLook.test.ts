import { expect, it } from 'vitest';
import { colors } from '../../theme';
import { buttonAccessibilityState, buttonFrameStyle, buttonLook } from './buttonLook';
import { buttonVariants } from './buttonVariants';

const variants = Object.entries(buttonVariants);

it.each(variants)('%s: „pracuju“ má klidový vzhled, ne vypnutý, ani při stisku', (_name, variant) => {
  expect(buttonLook(variant, { disabled: false, busy: true, pressed: false })).toBe(variant.idle);
  expect(buttonLook(variant, { disabled: false, busy: true, pressed: true })).toBe(variant.idle);
});

it.each(variants)('%s: v klidu, při stisku a vypnuté má svůj vzhled', (_name, variant) => {
  expect(buttonLook(variant, { disabled: false, busy: false, pressed: false })).toBe(variant.idle);
  expect(buttonLook(variant, { disabled: false, busy: false, pressed: true })).toBe(variant.pressed);
  expect(buttonLook(variant, { disabled: true, busy: false, pressed: false })).toBe(variant.disabled);
  expect(buttonLook(variant, { disabled: true, busy: true, pressed: true })).toBe(variant.disabled);
});

it.each([
  [{ disabled: true, busy: false }, { disabled: true, busy: false }],
  [{ disabled: false, busy: true }, { disabled: true, busy: true }],
  [{ disabled: true, busy: true }, { disabled: true, busy: true }],
  [{ disabled: false, busy: false }, { disabled: false, busy: false }],
])('vypnuté i „pracuju“ stisk nepustí a čtečka je hlásí jako nedostupné (%o)', (input, state) => {
  expect(buttonAccessibilityState(input)).toEqual(state);
});

it('odkaz nemá podklad ani okraj, outline má okraj z registru', () => {
  expect(buttonFrameStyle(buttonVariants.link.idle)).toEqual({ backgroundColor: undefined, borderWidth: 0, borderColor: undefined });
  expect(buttonFrameStyle(buttonVariants.outline.pressed)).toEqual({
    backgroundColor: colors.fill.surfaceSoft,
    borderWidth: 2,
    borderColor: colors.line.strong,
  });
});
