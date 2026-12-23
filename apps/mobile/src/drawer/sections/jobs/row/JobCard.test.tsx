import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { RecordRow } from '../../../records/recordSource';
import { JobCard } from './JobCard';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const NBSP = '\u00a0';

/** Řádek zakázky s penězi, jak je posílá server (`job.money`); `null` je čtení bez peněz (člen firmy, starší odpověď). */
const row = (money: NonNullable<RecordRow['job']>['money']): RecordRow => ({
  address: 'jobs/2',
  kind: 'jobs',
  title: 'Podlaha 2026',
  subtitle: 'Horáková',
  date: null,
  status: 'quoted',
  initial: null,
  origin: null,
  job: { customer: { address: 'people/2', name: 'Horáková', short_name: null, initial: 'H', name_forms: null }, sentence: null, progress: null, quoted_at: null, muted: false, money },
});
const offered = (payable_hellers: number | null, state: string) => row({ currency: 'CZK', quote: { address: 'quotes/1', payable_hellers, state }, paid_hellers: 0 });

async function shown(card: RecordRow) {
  const screen = await renderNative(<JobCard row={card} today={null} onOpen={() => undefined} />);

  return { texts: textsOf(screen), spoken: readableOf(screen).map((node) => node.props.accessibilityLabel) };
}

it.each([
  [1_254_600, 'accepted', `nabídka 12${NBSP}546${NBSP}Kč, přijata`],
  [1_254_600, 'declined', `nabídka 12${NBSP}546${NBSP}Kč, odmítnuta`],
  [null, 'sent', 'nabídka bez částky, odeslána'],
  [1_254_600, 'novinka', `nabídka 12${NBSP}546${NBSP}Kč`],
])('karta říká v podtitulu nabídku ze serveru se slovem stavu (%s, %s) a čtečka totéž', async (payable, state, words) => {
  const { texts, spoken } = await shown(offered(payable, state));

  expect(texts).toContain(`Horáková · ${words}`);
  expect(spoken).toEqual([`Podlaha 2026, Horáková · ${words}, Nabídnuto`]);
});

it.each([
  ['bez odeslané nabídky', row({ currency: 'CZK', quote: null, paid_hellers: 480_000 })],
  ['bez peněz ze serveru', row(null)],
])('karta %s má v podtitulu jen to, co poslal server', async (_, card) => {
  const { spoken } = await shown(card);

  expect(spoken).toEqual(['Podlaha 2026, Horáková, Nabídnuto']);
});
