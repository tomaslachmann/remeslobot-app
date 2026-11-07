import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../testSupport/renderNative';
import type { ConversationBlock } from './blockModule';
import { BlockView } from './conversationBlocks';
import { blockSamples, part, sampleToday } from './stories/blockSamples';

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../ui/icon/Icon', async () => (await import('../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const show = (block: ConversationBlock) => renderNative(<BlockView block={block} today={sampleToday} />);
const spoken = async (block: ConversationBlock) => readableOf(await show(block)).map((node) => node.props.accessibilityLabel);

it('den ukáže nadpis dne a termíny s časem, kdo a co; návrh se slovem', async () => {
  const day = await show(blockSamples.day);

  expect(textsOf(day)).toEqual(['Pátek 30. října', '7:30', '14:00', 'Svoboda', 'Pokládka, 2. den · práce', '15:00', '16:00', 'Horáková', 'Podlaha 2026 · zaměření', 'návrh']);
  expect(readableOf(day).map((node) => node.props.accessibilityLabel)).toEqual([
    'od 7:30 do 14:00, Svoboda, Pokládka, 2. den · práce',
    'od 15:00 do 16:00, Horáková, Podlaha 2026 · zaměření, návrh',
  ]);
});

it('týden ukáže dny s termíny jako „Horáková 13:00“, člověka bez krátkého jména celým jménem', async () => {
  const week = await show(blockSamples.week);

  expect(textsOf(week)).toEqual(expect.arrayContaining(['29. 10. – 4. 11.', 'Svoboda 8:00, Horáková 13:00 · návrh', 'Jan Kučera 9:00 · návrh']));
  expect(readableOf(week).map((node) => node.props.accessibilityLabel)).toEqual([
    'čtvrtek 29. října, Svoboda 8:00, Horáková 13:00 · návrh',
    'pátek 30. října, Svoboda 7:30',
    'úterý 3. listopadu, Jan Kučera 9:00 · návrh',
  ]);
});

it('měsíc začíná pondělím a čtečka přečte každý den se jmény, volný den slovem', async () => {
  const labels = await spoken(blockSamples.month);

  expect(labels).toHaveLength(30);
  expect(labels.slice(0, 5)).toEqual([
    'neděle 1. listopadu, volno',
    'pondělí 2. listopadu, Svoboda 7:30',
    'úterý 3. listopadu, Horáková 13:00 · návrh',
    'středa 4. listopadu, volno',
    'čtvrtek 5. listopadu, Svoboda 7:30',
  ]);
});

it('volno ukáže okna po dnech a řekne, co Bára v kalendáři nevidí', async () => {
  const free = await show(blockSamples.freeTime);

  expect(textsOf(free)).toEqual(expect.arrayContaining(['Nevidím soukromé obsazení ani nepřítomnosti, volno ověř.', 'PO', '2', '7:00–17:00', '11:00–17:00']));
  expect(readableOf(free).map((node) => node.props.accessibilityLabel)).toEqual(['pondělí 2. listopadu, 7:00–17:00', 'úterý 3. listopadu, 11:00–17:00']);
});

it('návštěvy ukážou zákazníka krátkým jménem s počtem a návštěvy od nejnovější', async () => {
  const visits = await show(blockSamples.visits);

  expect(textsOf(visits)).toEqual(expect.arrayContaining(['Malý · 2 návštěvy', 'říj 26', '14', 'Oprava prahu']));
  expect(readableOf(visits).map((node) => node.props.accessibilityLabel)).toEqual([
    'středa 14. října, Oprava prahu, práce · 8:00–10:30',
    'úterý 3. června, Pokládka · koupelna, práce · 8:00–16:00',
  ]);
});

it('zákazník bez krátkého jména se ukáže celým jménem, bez jména slovy „Bez jména“', async () => {
  const day = await show({
    type: 'schedule_day',
    slots: { date: '2026-10-30', appointments: [part('Jana Horáková', '2026-10-30T13:00', '2026-10-30T14:00'), part(null, '2026-10-30T15:00', '2026-10-30T16:00')] },
  });
  const visits = await show({ type: 'visits', slots: { customer: 'Tomáš Malý', visits: [] } });

  expect(textsOf(day)).toEqual(expect.arrayContaining(['Jana Horáková', 'Bez jména']));
  expect(textsOf(visits)).toEqual(['Tomáš Malý · 0 návštěv', 'Zatím žádná návštěva']);
});

it('prázdný den a prázdný týden to řeknou větou', async () => {
  expect(textsOf(await show({ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [] } }))).toEqual(['Pátek 30. října', 'Nic v kalendáři']);
  expect(textsOf(await show({ type: 'schedule_week', slots: { from: '2026-11-02', to: '2026-11-04', appointments: [] } }))).toEqual(
    expect.arrayContaining(['Celý týden volno']),
  );
});
