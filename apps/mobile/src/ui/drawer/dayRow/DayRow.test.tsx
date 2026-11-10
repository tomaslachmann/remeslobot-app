import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { DayRow } from './DayRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const today = { when: 'today', dayName: 'ČT', dayNumber: '29', spokenDate: 'čtvrtek 29. října', title: 'Dnes · 11 věcí', summary: 'Svoboda hotovo, nabídka odeslaná' } as const;

it('ťuknutí na řádek otevře den', async () => {
  const onPress = vi.fn();
  const row = await renderNative(<DayRow {...today} onPress={onPress} />);

  await tap(byLabel(row, 'čtvrtek 29. října, Dnes · 11 věcí, Svoboda hotovo, nabídka odeslaná'));

  expect(onPress).toHaveBeenCalledOnce();
});

it('řádek ukáže den v dlaždici, nadpis a shrnutí jednou větou', async () => {
  const row = await renderNative(<DayRow {...today} when="earlier" dayName="ST" dayNumber="28" title="Středa · 9 věcí" summary="Malý zaplatil" onPress={vi.fn()} />);

  expect(textsOf(row)).toEqual(['ST', '28', 'Středa · 9 věcí', 'Malý zaplatil']);
});

it('čtečka přečte datum slovy místo zkratky a čísla, celý řádek jako tlačítko', async () => {
  const row = await renderNative(<DayRow {...today} onPress={vi.fn()} />);

  expect(readableOf(row).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([
    ['button', 'čtvrtek 29. října, Dnes · 11 věcí, Svoboda hotovo, nabídka odeslaná'],
  ]);
});

it('řádek bez ťuknutí není tlačítko a nemá šipku, čtečka ho jen přečte', async () => {
  const row = await renderNative(<DayRow {...today} />);

  expect(readableOf(row).map((node) => [node.type, node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([
    ['View', undefined, 'čtvrtek 29. října, Dnes · 11 věcí, Svoboda hotovo, nabídka odeslaná'],
  ]);
  expect(byType(row, 'Pressable')).toEqual([]);
  expect(byType(row, 'Icon')).toEqual([]);
});

it('řádek s ťuknutím šipku má', async () => {
  const row = await renderNative(<DayRow {...today} onPress={vi.fn()} />);

  expect(byType(row, 'Icon').map((icon) => icon.props.name)).toEqual(['chevron']);
});
