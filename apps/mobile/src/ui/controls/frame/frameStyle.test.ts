import { expect, it } from 'vitest';
import { colors } from '@/ui/theme';
import { buttonVariants } from '@/ui/controls/button/buttonVariants';
import { frameStyle } from './frameStyle';

it('rám bez podkladu a okraje zůstane průhledný a bez okraje', () => {
  expect(frameStyle(buttonVariants.link.idle)).toEqual({ backgroundColor: undefined, borderWidth: 0, borderColor: undefined });
});

it('podklad a okraj vzhledu přejdou do stylu', () => {
  expect(frameStyle(buttonVariants.outline.pressed)).toEqual({
    backgroundColor: colors.fill.surfaceSoft,
    borderWidth: 2,
    borderColor: colors.line.strong,
  });
});

it('odsazení se zmenší o šířku okraje, takže obsah i šířka zůstanou na místě', () => {
  const padding = { horizontal: 24, start: 12, end: 16 };
  const idle = frameStyle(buttonVariants.outline.idle, padding);
  const pressed = frameStyle(buttonVariants.outline.pressed, padding);

  expect(idle).toMatchObject({ paddingHorizontal: 23, paddingStart: 11, paddingEnd: 15 });
  expect(pressed).toMatchObject({ paddingHorizontal: 22, paddingStart: 10, paddingEnd: 14 });
  expect(Number(idle.paddingHorizontal) + Number(idle.borderWidth)).toBe(Number(pressed.paddingHorizontal) + Number(pressed.borderWidth));
});

it('bez okraje zůstane odsazení celé a chybějící strana se nenastaví', () => {
  expect(frameStyle(buttonVariants.primary.idle, { horizontal: 24 })).toMatchObject({ paddingHorizontal: 24, paddingStart: undefined });
});
