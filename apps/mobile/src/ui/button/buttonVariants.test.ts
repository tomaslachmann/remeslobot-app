import { expect, it } from 'vitest';
import { colors } from '../theme';
import { buttonVariants } from './buttonVariants';

/** Tlačítka jsou jen inkoust, šedá a obrys (návrh 8b, pravidlo 4): podklad je z téhle sady. */
const buttonBackgrounds: readonly string[] = [
  colors.fill.ink,
  colors.fill.inkPressed,
  colors.fill.surface,
  colors.fill.surfacePressed,
  colors.fill.surfaceSoft,
  colors.fill.paper,
  colors.disabled.fill,
];

const looks = Object.entries(buttonVariants).flatMap(([variant, states]) =>
  Object.entries(states).map(([state, look]) => [`${variant} (${state})`, look] as const),
);

it.each(looks)('tlačítko %s nemá Žár ani jinou barvu mimo inkoust, šedou a papír', (_name, look) => {
  expect(buttonBackgrounds).toContain(look.background);
  expect([colors.bara.ember, colors.text.emberDark]).not.toContain(look.label);
});
