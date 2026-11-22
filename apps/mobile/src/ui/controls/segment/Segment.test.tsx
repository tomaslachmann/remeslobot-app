import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byLabel, renderNative, tap, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { Segment } from './Segment';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const options = [
  { value: 'voice', label: 'Hlasem' },
  { value: 'text', label: 'Textem' },
] as const;
type Mode = (typeof options)[number]['value'];

const checkedOf = (segment: TestInstance) =>
  visibleToReaderOf(segment)
    .filter((node) => node.props.accessibilityRole === 'radio')
    .map((node) => node.props.accessibilityState.checked);

it('bez hodnoty není zvolená žádná volba a ťuknutí řekne, kterou člověk vybral', async () => {
  const chosen: Mode[] = [];
  const segment = await renderNative(<Segment label="Jak chceš mluvit s Bárou" options={options} value={null} onChange={(mode) => chosen.push(mode)} />);

  expect(checkedOf(segment)).toEqual([false, false]);
  await tap(byLabel(segment, 'Textem'));
  expect(chosen).toEqual(['text']);
});

it('s hodnotou je zvolená právě její volba', async () => {
  const segment = await renderNative(<Segment label="Jak chceš mluvit s Bárou" options={options} value="voice" onChange={() => undefined} />);

  expect(checkedOf(segment)).toEqual([true, false]);
});
