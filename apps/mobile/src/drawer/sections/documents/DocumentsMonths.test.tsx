import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordRow } from '../../records/recordSource';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { monthGroups } from './monthGroups';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const row = (id: string, date: string | null): RecordRow => ({ address: `invoices/${id}`, kind: 'invoices', title: `Faktura ${id}`, subtitle: null, date, status: 'paid', initial: null, origin: null, job: null });

it('řádky téhož měsíce tvoří jednu skupinu v pořadí ze serveru, řádky bez data skupinu bez měsíce', () => {
  const groups = monthGroups([row('a', '2026-11-29T10:00:00+01:00'), row('b', '2026-11-02T08:00:00+01:00'), row('c', '2026-10-30T23:30:00+01:00'), row('d', null)]);

  expect(groups.map(({ month, rows }) => [month, rows.map(({ title }) => title)])).toEqual([
    ['2026-11', ['Faktura a', 'Faktura b']],
    ['2026-10', ['Faktura c']],
    [null, ['Faktura d']],
  ]);
});

it('měsíc je z textu data v pásmu firmy, nic se nepřepočítává: půlnoc 1. 11. v +01:00 patří do listopadu, i když je v UTC ještě říjen', () => {
  const groups = monthGroups([row('a', '2026-11-01T00:30:00+01:00'), row('b', '2026-10-31T23:59:00+01:00')]);

  expect(groups.map(({ month, rows }) => [month, rows.length])).toEqual([['2026-11', 1], ['2026-10', 1]]);
});

it('seznam Dokladů má nadpis každého měsíce (nadpis je záhlaví pro čtečku) a pod ním jeho doklady', async () => {
  const items = [row('a', '2026-11-29T10:00:00+01:00'), row('b', '2025-12-02T08:00:00+01:00')];
  const { services } = fakeServices(() => ({ status: 200, body: { items, count: 2, next_cursor: null } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="documents" />
    </QueryClientProvider>,
  );
  await settle();

  expect(textsOf(screen).filter((text) => /^(Listopad 2026|Prosinec 2025)$/.test(text))).toEqual(['Listopad 2026', 'Prosinec 2025']);
  expect(byType(screen, 'Text').filter((node) => node.props.accessibilityRole === 'header').map((node) => node.props.children)).toEqual(expect.arrayContaining(['Listopad 2026', 'Prosinec 2025']));
});
