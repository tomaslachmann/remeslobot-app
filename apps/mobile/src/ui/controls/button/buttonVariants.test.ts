import { expect, it } from 'vitest';
import { colors } from '../../theme';
import { buttonVariants } from './buttonVariants';

/** Tlačítka jsou jen inkoust, šedá a obrys (návrh 8b, pravidlo 4): podklad je z téhle sady. */
const buttonBackgrounds: readonly (string | null)[] = [
  colors.fill.ink,
  colors.fill.inkPressed,
  colors.fill.surface,
  colors.fill.surfacePressed,
  colors.fill.surfaceSoft,
  colors.fill.paper,
  colors.disabled.fill,
  null,
];

const looks = Object.entries(buttonVariants).flatMap(([variant, { shape: _shape, ...states }]) =>
  Object.entries(states).map(([state, look]) => [`${variant} (${state})`, look] as const),
);

it.each(looks)('tlačítko %s nemá Žár ani jinou barvu mimo inkoust, šedou a papír', (_name, look) => {
  expect(buttonBackgrounds).toContain(look.background);
  expect([colors.bara.ember, colors.text.emberDark]).not.toContain(look.label);
});

it('návrh má čtyři typy tlačítek a nevratnou akci jako odkaz', () => {
  expect(Object.keys(buttonVariants)).toEqual(['primary', 'secondary', 'outline', 'link', 'irreversibleLink']);
  expect(buttonVariants.irreversibleLink.shape).toBe('link');
  expect(buttonVariants.irreversibleLink.idle.label).toBe(colors.status.irreversible.foreground);
});

it('outline má v klidu obrys inkoustem 1, při stisku 2 a vypnutý šedý', () => {
  expect(buttonVariants.outline.idle.outline).toEqual({ line: colors.line.strong, width: 1 });
  expect(buttonVariants.outline.pressed.outline).toEqual({ line: colors.line.strong, width: 2 });
  expect(buttonVariants.outline.disabled.outline).toEqual({ line: colors.disabled.line, width: 1 });
});
