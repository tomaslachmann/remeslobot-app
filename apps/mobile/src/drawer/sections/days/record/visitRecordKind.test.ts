import { expect, it, vi } from 'vitest';
import { recordKind } from '../../../records/kinds/recordKinds';
import type { RecordRow } from '../../../records/recordSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

const visit = (date: string | null): RecordRow => ({ address: 'visits/1', kind: 'visits', title: 'Podlaha', subtitle: null, date, status: null, initial: null, origin: null, job: null });
const hrefOf = (row: RecordRow) => recordKind('visits')?.detailHref?.('firma-1', row);

it('návštěva vede na den, kdy začala, podle data v pásmu firmy, ne podle UTC', () => {
  expect(hrefOf(visit('2026-10-29T00:30:00+01:00'))).toEqual({ pathname: '/(app)/companies/[company]/drawer/days/[date]', params: { company: 'firma-1', date: '2026-10-29' } });
});

it('návštěva bez data nemá kam vést', () => {
  expect(hrefOf(visit(null))).toBeUndefined();
});
