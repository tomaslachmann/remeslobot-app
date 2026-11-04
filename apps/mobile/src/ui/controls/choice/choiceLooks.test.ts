import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast } from '../../theme';
import { choiceAccessibilityState, choiceFrameStyle, choiceLook, choiceLooks } from './choiceLooks';

it('zapnutá volba je inkoust bez okraje, vypnutá papír s okrajem 1', () => {
  expect(choiceLook(true)).toBe(choiceLooks.selected);
  expect(choiceLook(false)).toBe(choiceLooks.unselected);
  expect(choiceFrameStyle(choiceLooks.selected)).toEqual({ backgroundColor: colors.fill.ink, borderWidth: 0, borderColor: undefined });
  expect(choiceFrameStyle(choiceLooks.unselected)).toEqual({ backgroundColor: colors.fill.paper, borderWidth: 1, borderColor: colors.line.control });
});

it.each(Object.entries(choiceLooks))('text volby %s má kontrast aspoň 4.5 : 1', (_name, look) => {
  expect(contrastRatio(look.label, look.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('čtečka slyší, jestli je volba zapnutá, a vypnutou nepustí', () => {
  expect(choiceAccessibilityState(true, false)).toEqual({ checked: true, selected: true, disabled: false });
  expect(choiceAccessibilityState(false, true)).toEqual({ checked: false, selected: false, disabled: true });
});
