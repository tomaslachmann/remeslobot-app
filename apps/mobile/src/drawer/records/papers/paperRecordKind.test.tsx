import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { COMPANY } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { SearchRecords } from '../../search/result/records/SearchRecords';
import type { RecordRow } from '../recordSource';
import { useOpenRecord } from '../row/useOpenRecord';
import { paperRow } from './paperFixtures';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
});

const paper = (home?: string): RecordRow => ({ ...paperRow('5', 'Záruční list', '2026-12-01T10:00:00+01:00'), ...(home === undefined ? {} : { home }) });
const LABEL = 'Záruční list, Jana Horáková';

/** Záznamy pod větou Báry s otevíráním, jaké má obrazovka výsledku hledání. */
function Results({ row }: { row: RecordRow }) {
  return <SearchRecords records={[row]} today={null} onOpen={useOpenRecord(COMPANY, (leave) => leave, 'search')} />;
}

it.each([
  ['jobs/3', { pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: COMPANY, job: '3', from: 'search' } }],
  ['people/7', { pathname: '/(app)/companies/[company]/drawer/people/[person]', params: { company: COMPANY, person: '7', from: 'search' } }],
])('ťuknutí na dokument z hledání vede do detailu, kde dokument je (%s)', async (home, href) => {
  const screen = await renderNative(<Results row={paper(home)} />);
  await tap(buttonNamed(screen, LABEL));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href }]);
});

it('dokument z odpovědi uložené dřív (bez místa) se jen přečte a nikam nevede', async () => {
  const screen = await renderNative(<Results row={paper()} />);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([LABEL]);
  expect(buttonNamed(screen, LABEL)).toBeUndefined();
  expect(touchableOf(screen).filter((node) => node.props.onPress !== undefined)).toEqual([]);
});
