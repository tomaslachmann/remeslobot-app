import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { jobMoneyOf } from '@/drawer/sections/jobs/detail/money/jobMoneyFixtures';
import { JobMoneyTiles } from '@/drawer/sections/jobs/detail/money/JobMoneyTiles';
import { WholeDrawerScreen } from '@/drawer/whole/WholeDrawerScreen';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { LARGE_TEXT_SCALE } from './useLargeText';

const fontScale = vi.hoisted(() => ({ value: 1 }));

vi.mock('react-native', async () => {
  const mock = (await import('@/testSupport/nativeMock')).reactNativeMock;

  return { ...mock, useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: fontScale.value }) };
});
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(async () => {
  await unmountAll();
  fontScale.value = 1;
});

const styled = (screen: Awaited<ReturnType<typeof renderNative>>, key: string, value: unknown) =>
  byType(screen, 'View').filter((node) => [node.props.style].flat(2).some((style) => style?.[key] === value));

it.each([
  [1, 'row'],
  [LARGE_TEXT_SCALE, undefined],
])('dlaždice peněz zakázky při písmu %s: směr %s', async (scale, direction) => {
  fontScale.value = scale;
  const screen = await renderNative(<JobMoneyTiles money={jobMoneyOf()} />);

  expect(styled(screen, 'flexDirection', 'row')).toHaveLength(direction === 'row' ? 1 : 0);
});

it.each([
  [1, '30%'],
  [LARGE_TEXT_SCALE, '100%'],
])('dlaždice Šuplíku při písmu %s mají základ %s', async (scale, basis) => {
  fontScale.value = scale;
  provideServices(fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'people' }] } })).services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  expect(styled(screen, 'flexBasis', basis).length).toBeGreaterThan(0);
});
