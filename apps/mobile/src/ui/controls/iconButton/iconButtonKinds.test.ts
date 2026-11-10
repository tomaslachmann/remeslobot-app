import { expect, it } from 'vitest';
import { colors, minimumTouchTarget } from '@/ui/theme';
import { touchSlop } from '@/ui/controls/button/buttonShapes';
import { iconButtonKinds } from './iconButtonKinds';

const kinds = Object.entries(iconButtonKinds);

it.each(kinds)('%s má popisek pro čtečku a cíl dotyku aspoň 44 (menší s přesahem dotyku)', (_name, kind) => {
  expect(kind.label).not.toBe('');
  expect(kind.size + 2 * touchSlop(kind.size)).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('Žár má jen nahrávání, kde Bára poslouchá; ostatní jsou inkoust a šedá', () => {
  const withEmber = kinds.filter(([, kind]) => [kind.background, kind.pressedBackground].includes(colors.bara.ember)).map(([name]) => name);

  expect(withEmber).toEqual(['recording']);
});

it('rozměry podle návrhu: mikrofon, nahrávání a zrušení hledání 52, zpět a zavřít 44', () => {
  const measured = ['microphone', 'recording', 'back', 'close', 'cancelSearch'];
  expect(kinds.filter(([name]) => measured.includes(name)).map(([name, kind]) => [name, kind.size, kind.iconSize])).toEqual([
    ['microphone', 52, 22],
    ['recording', 52, 20],
    ['back', 44, 16],
    ['close', 44, 16],
    ['cancelSearch', 52, 18],
  ]);
});
