import { expect, it } from 'vitest';
import { colors, minimumTouchTarget } from '../../theme';
import { iconButtonKinds } from './iconButtonKinds';

const kinds = Object.entries(iconButtonKinds);

it.each(kinds)('%s má popisek pro čtečku a cíl dotyku aspoň 44', (_name, kind) => {
  expect(kind.label).not.toBe('');
  expect(kind.size).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('Žár (podklad, stisk i kruh) má jen nahrávání, kde Bára poslouchá; ostatní jsou inkoust a šedá', () => {
  const withEmber = kinds
    .filter(([, kind]) => [kind.background, kind.pressedBackground, kind.halo?.fill].includes(colors.bara.ember))
    .map(([name]) => name);

  expect(withEmber).toEqual(['recording']);
});

it('rozměry podle návrhu: mikrofon a nahrávání 52, zpět a zavřít 44', () => {
  expect(kinds.map(([name, kind]) => [name, kind.size, kind.iconSize])).toEqual([
    ['microphone', 52, 22],
    ['recording', 52, 20],
    ['back', 44, 16],
    ['close', 44, 16],
  ]);
});
