import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../../../testSupport/nativeMock';
import { renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { FilterPills } from './FilterPills';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const options = [
  { value: 'all', label: 'Všechno' },
  { value: 'floor', label: 'Podlaha 2026' },
  { value: 'bathroom', label: 'Koupelna 2024' },
] as const;

const render = (onChange = vi.fn()) => renderNative(<FilterPills label="Zúžit historii na zakázku" options={options} value="floor" onChange={onChange} />);

it('ťuknutí na volbu ji pošle volajícímu', async () => {
  const onChange = vi.fn();
  const filter = await render(onChange);

  await tap(visibleToReaderOf(filter).find((node) => node.props.accessibilityLabel === 'Koupelna 2024'));

  expect(onChange).toHaveBeenCalledExactlyOnceWith('bathroom');
});

it('čtečka slyší skupinu voleb s názvem a u každé, jestli je zvolená', async () => {
  const filter = await render();
  const reader = visibleToReaderOf(filter);

  expect(reader.find((node) => node.props.accessibilityRole === 'radiogroup')?.props.accessibilityLabel).toBe('Zúžit historii na zakázku');
  expect(reader.filter((node) => node.props.accessibilityRole === 'radio').map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked])).toEqual([
    ['Všechno', false],
    ['Podlaha 2026', true],
    ['Koupelna 2024', false],
  ]);
  expect(textsOf(filter)).toEqual(['Všechno', 'Podlaha 2026', 'Koupelna 2024']);
});

it('pilulka nižší než 44 má dotyk aspoň 44', async () => {
  const filter = await render();
  const pills = visibleToReaderOf(filter).filter((node) => node.props.accessibilityRole === 'radio');

  expect(pills.map((pill) => 36 + 2 * pill.props.hitSlop)).toEqual([44, 44, 44]);
});
