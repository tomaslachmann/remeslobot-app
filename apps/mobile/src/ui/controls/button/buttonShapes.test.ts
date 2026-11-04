import { expect, it } from 'vitest';
import { controlSizes, minimumTouchTarget, typography } from '../../theme';
import { buttonShapes, touchSlop } from './buttonShapes';

it.each([
  ['L', 52, 0],
  ['M', 44, 0],
  ['S', 36, 4],
] as const)('pilulka %s má výšku %i a přesah dotyku %i, takže cíl je aspoň 44', (size, height, slop) => {
  const form = buttonShapes.pill(size);

  expect(form.frame.minHeight).toBe(height);
  expect(form.padding).toEqual({ horizontal: controlSizes[size].paddingHorizontal });
  expect(form.hitSlop).toBe(slop);
  expect(height + 2 * form.hitSlop).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('písmo popisku je role z typografie: L 16, M 15, S 13', () => {
  expect([buttonShapes.pill('L').label, buttonShapes.pill('M').label, buttonShapes.pill('S').label]).toEqual([
    typography.control,
    typography.calloutStrong,
    typography.controlSmall,
  ]);
  expect(controlSizes.L.label.fontSize).toBe(16);
});

it.each(['L', 'M'] as const)('odkaz %s je podtržený text 15 s cílem dotyku 44', (size) => {
  const form = buttonShapes.link(size);

  expect(form.frame.minHeight).toBe(minimumTouchTarget);
  expect(form.label).toEqual({ ...typography.calloutStrong, textDecorationLine: 'underline' });
});

it('odkaz S („Vrátit“ ve stopě) je podtržený text 12 a cíl dotyku 44 dorovná přesahem', () => {
  const form = buttonShapes.link('S');

  expect(form.label).toEqual({ ...typography.caption, textDecorationLine: 'underline' });
  expect(Number(form.frame.minHeight) + 2 * form.hitSlop).toBe(minimumTouchTarget);
});

it('přesah dotyku vyšších prvků je nula', () => {
  expect(touchSlop(52)).toBe(0);
  expect(touchSlop(30)).toBe(7);
});
