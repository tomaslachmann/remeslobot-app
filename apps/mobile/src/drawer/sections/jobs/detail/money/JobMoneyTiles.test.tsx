import { afterEach, expect, it, vi } from 'vitest';
import { badgeKinds } from '@/ui/status/badge/badgeKinds';
import { readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { jobMoneyOf } from './jobMoneyFixtures';
import { JobMoneyTiles, type JobMoney } from './JobMoneyTiles';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

const NBSP = '\u00a0';

/*
 * Dlaždice „Nabídka“ a „Zaplaceno“ v detailu zakázky (#1526). Aplikace jen ukazuje, co poslal server.
 *
 * | Situace | Co je vidět |
 * |---|---|
 * | odeslaná nabídka, nic zaplaceno | „Nabídka 12 546 Kč, Odeslána“ a „Zaplaceno 0 Kč“ |
 * | přijatá, odmítnutá, stažená, propadlá | pod částkou stejné slovo jako na odznaku nabídky v dokladech |
 * | stav, který aplikace nezná | částka bez slova stavu |
 * | nabídka bez částky | „bez částky“ |
 * | žádná nabídka neodešla | jen „Zaplaceno“ |
 * | jiná měna | částky v měně ze serveru |
 */

const quoteIn = (state: string, payable_hellers: number | null = 1_254_600): JobMoney['quote'] => ({ address: 'quotes/1', payable_hellers, state });

async function shown(money: JobMoney) {
  const screen = await renderNative(<JobMoneyTiles money={money} />);

  return { texts: textsOf(screen), spoken: readableOf(screen).map((node) => node.props.accessibilityLabel) };
}

it('odeslaná nabídka a nic zaplaceno: obě dlaždice vedle sebe, čtečka přečte každou jednou větou', async () => {
  const { texts, spoken } = await shown(jobMoneyOf());

  expect(texts).toEqual(['Nabídka', `12${NBSP}546${NBSP}Kč`, 'Odeslána', 'Zaplaceno', `0${NBSP}Kč`]);
  expect(spoken).toEqual([`Nabídka, 12${NBSP}546${NBSP}Kč, Odeslána`, `Zaplaceno, 0${NBSP}Kč`]);
});

it('zaplaceno ukáže částku ze serveru i s haléři', async () => {
  const { spoken } = await shown(jobMoneyOf({ paid_hellers: 270_050 }));

  expect(spoken[1]).toBe(`Zaplaceno, 2${NBSP}700,50${NBSP}Kč`);
});

it.each([
  ['accepted', 'Přijata'],
  ['declined', 'Odmítnuta'],
  ['withdrawn', 'Stažena'],
  ['expired', 'Propadla'],
  ['lapsed', 'Propadla'],
])('nabídka ve stavu %s má pod částkou slovo „%s“', async (state, word) => {
  const { spoken } = await shown(jobMoneyOf({ quote: quoteIn(state) }));

  expect(spoken[0]).toBe(`Nabídka, 12${NBSP}546${NBSP}Kč, ${word}`);
});

it('stav, který aplikace nezná, ukáže částku bez slova stavu', async () => {
  const { texts, spoken } = await shown(jobMoneyOf({ quote: quoteIn('novinka') }));

  expect(texts).toEqual(['Nabídka', `12${NBSP}546${NBSP}Kč`, 'Zaplaceno', `0${NBSP}Kč`]);
  expect(spoken[0]).toBe(`Nabídka, 12${NBSP}546${NBSP}Kč`);
});

it('nabídka bez částky říká „bez částky“, ne nulu', async () => {
  const { spoken } = await shown(jobMoneyOf({ quote: quoteIn('sent', null) }));

  expect(spoken[0]).toBe('Nabídka, bez částky, Odeslána');
});

it('dokud žádná nabídka neodešla, je vidět jen „Zaplaceno“', async () => {
  const { texts, spoken } = await shown(jobMoneyOf({ quote: null, paid_hellers: 480_000 }));

  expect(texts).toEqual(['Zaplaceno', `4${NBSP}800${NBSP}Kč`]);
  expect(spoken).toEqual([`Zaplaceno, 4${NBSP}800${NBSP}Kč`]);
});

it('částky jsou v měně, kterou poslal server', async () => {
  const { spoken } = await shown(jobMoneyOf({ currency: 'EUR', paid_hellers: 12_000 }));

  expect(spoken).toEqual([`Nabídka, 12${NBSP}546${NBSP}EUR, Odeslána`, `Zaplaceno, 120${NBSP}EUR`]);
});

it('slovo stavu je slovo odznaku nabídky z dokladů, ne vlastní', async () => {
  const { spoken } = await shown(jobMoneyOf({ quote: quoteIn('lapsed') }));

  expect(spoken[0]).toBe(`Nabídka, 12${NBSP}546${NBSP}Kč, ${badgeKinds.quoteExpired.label}`);
});
