import type { TextInputProps, ViewStyle } from 'react-native';
import { expect, it } from 'vitest';
import { colors, emberPlaces, type FillColor, type LineColor, type TextColor } from '..';

it('Žár smí jen na výslovný seznam míst (Q9): koule a tlačítko nahrávání', () => {
  expect(Object.keys(emberPlaces)).toEqual(['orb', 'recordButton']);
  expect(emberPlaces.orb(colors.bara.ember)).toBe('#ff7a50');
});

/**
 * Mimo seznam místa Žár a barvy koule nepustí `tsc` (`pnpm typecheck`): každý řádek
 * s `@ts-expect-error` musí být chyba, jinak typová kontrola selže.
 */
it('Žár ani barvy koule nejdou do role, stylu ani kurzoru pole', () => {
  // @ts-expect-error Žár není výplň (odznak, tlačítko)
  const fill: FillColor = colors.bara.ember;
  // @ts-expect-error barva koule není text
  const text: TextColor = colors.orb.ring[1];
  // @ts-expect-error Žár není okraj
  const line: LineColor = colors.bara.ember;
  // @ts-expect-error Žár nejde přímo do stylu
  const style: ViewStyle = { backgroundColor: colors.bara.ember };
  // @ts-expect-error kurzor pole Žár nemá (Q9)
  const cursor: TextInputProps['cursorColor'] = colors.bara.ember;
  // @ts-expect-error místo mimo seznam neexistuje
  const outsidePlace = () => emberPlaces.fieldCursor(colors.bara.ember);

  expect([fill, text, line, style, cursor, outsidePlace]).toHaveLength(6);
});
