import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act } from 'react';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, labelledOf, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationBlock } from './blockModule';
import { BlockView } from './conversationBlocks';
import { dayLook, dayPerson } from './kinds/scheduleMonth/scheduleMonthBlock';
import { blockSamples, part, sampleToday } from './stories/blockSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const show = (block: ConversationBlock, openSection = vi.fn(), openPerson = vi.fn()) =>
  renderNative(<BlockView block={block} today={sampleToday} openSection={openSection} openPerson={openPerson} sendText={vi.fn()} busy={false} />);
const spoken = async (block: ConversationBlock) => readableOf(await show(block)).map((node) => node.props.accessibilityLabel);

it('neznámý stav termínu z novějšího serveru ukáže jako návrh i čtečce', async () => {
  // @ts-expect-error Stav mimo výčet může přijít jen po síti.
  const unknown = part('Horáková', '2026-10-30T15:00', '2026-10-30T16:00', { state: 'future_state' });
  const day = await show({ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [unknown] } });

  expect(textsOf(day)).toContain('návrh');
  expect(readableOf(day).map((node) => node.props.accessibilityLabel)).toContainEqual(expect.stringContaining('Horáková, Pokládka vinylu, práce, návrh'));
});

it('den ukáže nadpis „z kalendáře“, termíny s tím, kdo, kde a co, a mezi nimi volno v pořadí času (#602)', async () => {
  const day = await show(blockSamples.day);

  expect(textsOf(day)).toEqual([
    'Pátek 30. října',
    'z kalendáře',
    '7:30',
    '14:00',
    'S',
    'Svoboda · Bubenečská 12, Praha 6',
    'Pokládka, 2. den · práce',
    '14:00',
    'Volno do 15:00',
    '15:00',
    '16:00',
    'H',
    'Horáková',
    'Podlaha 2026 · zaměření',
    'návrh',
    '16:00',
    'Volno do večera',
  ]);
  // Avatar čtečka nečte zvlášť: jméno řekne celý termín.
  expect(readableOf(day).map((node) => node.props.accessibilityLabel)).toEqual([
    'od 7:30 do 14:00, Svoboda, Bubenečská 12, Praha 6, Pokládka, 2. den, práce',
    'od 14:00, Volno do 15:00',
    'od 15:00 do 16:00, Horáková, Podlaha 2026, zaměření, návrh',
    'od 16:00, Volno do večera',
  ]);
});

it('den ze staršího serveru a termín bez zákazníka: bez avataru, místa a mezer', async () => {
  const day = await show(blockSamples.dayWithoutPeople);

  expect(textsOf(day)).not.toContain('S');
  expect(textsOf(day)).not.toContain('Volno do večera');
  expect(readableOf(day).map((node) => node.props.accessibilityLabel)).toEqual([
    'od 7:30 do 14:00, Svoboda, Pokládka, 2. den, práce',
    'od 15:00 do 16:00, Horáková, Podlaha 2026, zaměření, návrh',
    expect.stringContaining('od 17:00 do 18:00, '),
  ]);
});

it('den bez termínů s volnem celý den: věta a mezera do večera', async () => {
  const free = [{ start: '2026-10-30T07:00:00+01:00', end: '2026-10-30T17:00:00+01:00', extent: 'whole_day' as const }];
  const day = await show({ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [], free } });

  expect(textsOf(day)).toEqual(['Pátek 30. října', 'z kalendáře', 'Nic v kalendáři', '7:00', 'Volno do večera']);
});

it('týden ukáže dny s termíny jako „Horáková 13:00“, člověka bez krátkého jména celým jménem', async () => {
  const week = await show(blockSamples.week);

  expect(textsOf(week)).toEqual(expect.arrayContaining(['26. 10. – 1. 11.', 'Svoboda 8:00, Horáková 13:00 · návrh', 'Jan Kučera 9:00 · návrh']));
  expect(readableOf(week).map((node) => node.props.accessibilityLabel)).toEqual([
    'od pondělí 26. října do neděle 1. listopadu',
    'úterý 27. října, Jan Kučera od 9:00 do 10:00, návrh',
    'čtvrtek 29. října, Svoboda od 8:00 do 12:00, Horáková od 13:00 do 14:00, návrh',
    'pátek 30. října, Svoboda od 7:30 do 16:00',
  ]);
});

it('legenda týdne: lidé se jménem jednou, v pořadí, jak přijdou, a „návrh“; čtečka ji přeskočí (#602)', async () => {
  const week = await show(blockSamples.week);
  const texts = textsOf(week);

  expect(texts).toEqual(expect.arrayContaining(['Jan Kučera', 'Svoboda', 'Horáková', 'návrh']));
  expect(texts.filter((text) => text === 'Svoboda')).toHaveLength(1);
  expect(texts.indexOf('Jan Kučera')).toBeLessThan(texts.indexOf('Svoboda'));
  expect(texts).not.toContain('domluveno');
  expect(readableOf(week).map((node) => node.props.accessibilityLabel)).not.toContain('Svoboda');
});

it('legenda týdne bez lidí (starší server) říká stav slovy „domluveno“ a „návrh“', async () => {
  const texts = textsOf(await show(blockSamples.weekWithoutPeople));

  expect(texts).toEqual(expect.arrayContaining(['domluveno', 'návrh']));
  expect(texts).not.toContain('Svoboda');
});

it('měsíc začíná pondělím: 1. listopadu 2026 je neděle, stojí v prvním týdnu na posledním místě', async () => {
  const month = await show(blockSamples.month);
  const sunday = byLabel(month, 'neděle 1. listopadu, nic v kalendáři');
  const monday = byLabel(month, 'pondělí 2. listopadu, Svoboda od 7:30 do 16:00');

  expect(sunday?.parent?.children.indexOf(sunday)).toBe(6);
  expect(monday?.parent?.children.indexOf(monday)).toBe(0);
});

it('měsíc: čtečka přečte každý den se jmény, den bez termínů „nic v kalendáři“, nikdy „volno“', async () => {
  const labels = await spoken(blockSamples.month);

  expect(labels).toHaveLength(30);
  expect(labels.slice(0, 5)).toEqual([
    'neděle 1. listopadu, nic v kalendáři',
    'pondělí 2. listopadu, Svoboda od 7:30 do 16:00',
    'úterý 3. listopadu, Horáková od 13:00 do 14:00, návrh',
    'středa 4. listopadu, nic v kalendáři',
    'čtvrtek 5. listopadu, Svoboda od 7:30 do 16:00',
  ]);
  expect(labels.join(' ')).not.toContain('volno');
});

it('měsíc: místo legendy věta bez slova „volný“', async () => {
  const texts = textsOf(await show(blockSamples.month));

  expect(texts).toContain('Plná kolečka jsou potvrzené zakázky, obrys je návrh.');
  expect(texts).not.toContain('domluveno');
});

it('den s domluveným termínem i návrhem je plný, jen s návrhem obrys, bez termínů bez kolečka', () => {
  const proposed = part('Horáková', '2026-11-03T08:00', '2026-11-03T09:00', { state: 'awaiting_customer' });
  const agreed = part('Svoboda', '2026-11-03T13:00', '2026-11-03T14:00');

  expect(dayLook([proposed, agreed])).toBe('agreed');
  expect(dayLook([proposed])).toBe('proposed');
  expect(dayLook([])).toBeNull();
});

it('kolečko dne má barvu člověka, jehož termín dal dni vzhled; termín bez člověka žádnou (#602)', () => {
  const proposed = part('Horáková', '2026-11-03T08:00', '2026-11-03T09:00', { state: 'awaiting_customer', person_id: 'horakova' });
  const agreed = part('Svoboda', '2026-11-03T13:00', '2026-11-03T14:00', { person_id: 'svoboda' });

  expect(dayPerson([proposed, agreed], dayLook([proposed, agreed]))).toBe('svoboda');
  expect(dayPerson([proposed], dayLook([proposed]))).toBe('horakova');
  expect(dayPerson([part(null, '2026-11-03T13:00', '2026-11-03T14:00')], 'agreed')).toBeUndefined();
});

it('prázdný měsíc to řekne jednou větou a čtečka nečte třicetkrát totéž', async () => {
  const month = await show({ type: 'schedule_month', slots: { month: '2026-11', appointments: [] } });

  expect(textsOf(month)).toContain('Celý měsíc nic v kalendáři');
  expect(textsOf(month)).not.toContain('Plná kolečka jsou potvrzené zakázky, obrys je návrh.');
  expect(readableOf(month)).toEqual([]);
});

it('volno ukáže okna po dnech s titulkem z rozsahu dne a popiskem z termínů dne; řekne, co Bára nevidí (#602)', async () => {
  const free = await show(blockSamples.freeTime);

  expect(textsOf(free)).toEqual([
    '2. 11. – 4. 11.',
    'Nevím o tvých soukromých věcech a o tom, kdy nejsi v práci, tak si to ještě ověř.',
    'PO',
    '2',
    'Celý den',
    '7:00–17:00',
    'ÚT',
    '3',
    'Od 11:00',
    'Kučerová 8:00 · návrh',
    'ST',
    '4',
    'Celý den',
    '7:00–17:00',
  ]);
  expect(readableOf(free).map((node) => node.props.accessibilityLabel)).toEqual([
    'od pondělí 2. listopadu do středy 4. listopadu',
    'pondělí 2. listopadu, Celý den, od 7:00 do 17:00',
    'úterý 3. listopadu, Od 11:00, Kučerová od 8:00 do 11:00, návrh',
    'středa 4. listopadu, Celý den, od 7:00 do 17:00',
  ]);
});

it('okno do konce a od začátku bez termínů dne má pod titulkem rozmezí, část dne jen rozmezí', async () => {
  const windows = [
    { start: '2026-11-02T10:00:00+01:00', end: '2026-11-02T17:00:00+01:00', extent: 'until_end' as const },
    { start: '2026-11-03T07:00:00+01:00', end: '2026-11-03T14:00:00+01:00', extent: 'from_start' as const },
    { start: '2026-11-04T09:00:00+01:00', end: '2026-11-04T14:00:00+01:00', extent: 'part' as const },
  ];
  const free = await show({ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-04', windows, unknown: [] } });

  expect(textsOf(free)).toEqual(['2. 11. – 4. 11.', 'PO', '2', 'Od 10:00', '10:00–17:00', 'ÚT', '3', 'Do 14:00', '7:00–14:00', 'ST', '4', '9:00–14:00']);
  expect(readableOf(free).map((node) => node.props.accessibilityLabel).slice(3)).toEqual(['středa 4. listopadu, od 9:00 do 14:00']);
});

it('volno řekne jen to, o čem Bára neví; zdroj, který aplikace nezná, obecnou větou bez technického klíče', async () => {
  const body = (unknown: unknown) => show({ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-08', windows: [], unknown } } as ConversationBlock);

  expect(textsOf(await body(['busy_time']))).toContain('Žádné volné okno. Nevím o tvých soukromých věcech, tak si to ještě ověř.');
  expect(textsOf(await body(['absence']))).toContain('Žádné volné okno. Nevím o tom, kdy nejsi v práci, tak si to ještě ověř.');
  const newer = textsOf(await body(['foo_bar', 'absence'])).join(' ');
  expect(newer).toContain('Nevím o všem, co máš v plánu, tak si to ještě ověř.');
  expect(newer).not.toContain('foo_bar');
});

it('prázdné volno to řekne větou a bez řádků, čtečka přečte jen rozsah slovy', async () => {
  const empty = await show({ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-08', windows: [], unknown: [] } });

  expect(textsOf(empty)).toEqual(['2. 11. – 8. 11.', 'Žádné volné okno']);
  expect(readableOf(empty).map((node) => node.props.accessibilityLabel)).toEqual(['od pondělí 2. listopadu do neděle 8. listopadu']);
});

it('okno volna přes půlnoc ukáže den konce a čtečka ho řekne celý, v létě i v zimě podle zápisu serveru', async () => {
  const windows = [
    { start: '2026-06-01T22:00:00+02:00', end: '2026-06-02T06:00:00+02:00' },
    { start: '2026-10-25T01:30:00+02:00', end: '2026-10-25T04:00:00+01:00' },
  ];
  const free = await show({ type: 'free_time', slots: { from: '2026-06-01', to: '2026-10-25', windows, unknown: [] } });

  expect(textsOf(free)).toEqual(expect.arrayContaining(['22:00 – út 6:00', '1:30–4:00']));
  expect(readableOf(free).map((node) => node.props.accessibilityLabel)).toEqual([
    'od pondělí 1. června do neděle 25. října',
    'pondělí 1. června, od 22:00 do úterý 6:00',
    'neděle 25. října, od 1:30 do 4:00',
  ]);
});

it('návštěvy: zákazník s avatarem, skutečný počet „ze šuplíku“, délka z časů a pod kartou odkaz do šuplíku (#602)', async () => {
  const openPerson = vi.fn();
  const visits = await show(blockSamples.visits, vi.fn(), openPerson);

  expect(textsOf(visits)).toEqual(expect.arrayContaining(['M', 'Malý', '2 návštěvy · ze šuplíku', 'říj 26', '14', 'Oprava prahu · 2,5 h', 'Pokládka · koupelna · 8 h']));
  expect(labelledOf(visits).map((node) => node.props.accessibilityLabel)).toEqual([
    'Malý, 2 návštěvy · ze šuplíku',
    'středa 14. října, Oprava prahu, práce, od 8:00 do 10:30',
    'úterý 3. června, Pokládka · koupelna, práce, od 8:00 do 16:00',
    'Otevřít v šuplíku',
  ]);
  const link = buttonNamed(visits, 'Otevřít v šuplíku');
  await tap(link);
  expect(openPerson).toHaveBeenCalledExactlyOnceWith(blockSamples.visits.slots.person_id);
});

it('návštěvy: počet ze serveru i nad stropem; starší blok bez počtu od stropu přesné číslo netvrdí a odkaz nemá', async () => {
  const of = (count: number) =>
    Array.from({ length: count }, (_, index) => part('Tomáš Malý', `2026-10-${String(index + 1).padStart(2, '0')}T08:00`, `2026-10-${String(index + 1).padStart(2, '0')}T10:00`));

  expect(textsOf(await show({ type: 'visits', slots: { customer: 'Tomáš Malý', person_id: 'maly', total: 34, visits: of(20) } }))).toContain('34 návštěv · ze šuplíku');
  expect(textsOf(await show({ type: 'visits', slots: { customer: 'Tomáš Malý', visits: of(19) } }))).toContain('19 návštěv · ze šuplíku');
  const older = await show({ type: 'visits', slots: { customer: 'Tomáš Malý', visits: of(20) } });
  expect(textsOf(older)).toContain('poslední návštěvy · ze šuplíku');
  expect(textsOf(older)).not.toContain('Otevřít v šuplíku');
});

it('blok, který právě přišel, jednou vyjede a zazáří; starší v rozhovoru stojí (#602)', async () => {
  await renderNative(<BlockView block={blockSamples.visits} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={vi.fn()} busy={false} arriving />);
  expect(nativeSystem.transitions.size).toBe(2);

  resetNativeSystem();
  await show(blockSamples.visits);
  expect(nativeSystem.timings).toBe(0);
});

it('zákazník bez krátkého jména se ukáže celým jménem, bez jména slovy „Bez jména“', async () => {
  const day = await show({
    type: 'schedule_day',
    slots: { date: '2026-10-30', appointments: [part('Jana Horáková', '2026-10-30T13:00', '2026-10-30T14:00'), part(null, '2026-10-30T15:00', '2026-10-30T16:00')] },
  });
  const visits = await show({ type: 'visits', slots: { customer: 'Tomáš Malý', visits: [] } });

  expect(textsOf(day)).toEqual(expect.arrayContaining(['Jana Horáková', 'Bez jména']));
  expect(textsOf(visits)).toEqual(['Tomáš Malý', 'Zatím žádná návštěva · ze šuplíku']);
});

it('prázdný den a prázdný týden to řeknou větou', async () => {
  expect(textsOf(await show({ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [] } }))).toEqual(['Pátek 30. října', 'z kalendáře', 'Nic v kalendáři']);
  expect(textsOf(await show({ type: 'schedule_week', slots: { from: '2026-11-02', to: '2026-11-04', appointments: [] } }))).toEqual(
    expect.arrayContaining(['Celý týden nic v kalendáři']),
  );
});

it('co se Bára naučila: nadpis ze šablony, věty beze změny od nejstarší, o kom, původ a den; nic se neskloňuje', async () => {
  const learned = await show(blockSamples.learnedWeek);

  expect(textsOf(learned)).toEqual([
    'Tento týden jsem se naučila',
    'Zvonit dvakrát, mají psa.',
    'Jana Horáková · od zákazníka · 26. 10.',
    'Kolínko je přechodová lišta.',
    'z hovoru · 27. 10.',
    'Klíče od Pokládky vinylu jsou u sousedky.',
    'Pokládka vinylu · můj postřeh · 29. 10.',
    'S Janou Horákovou si tykáme.',
    'Z mého návrhu · Jana Horáková · 28. 10.',
    'Všechno, co jsem se naučila, je v Dohodách',
  ]);
  expect(readableOf(learned).map((node) => node.props.accessibilityLabel)).toContain('Zvonit dvakrát, mají psa., Jana Horáková · od zákazníka · 26. 10.');
});

it('co se Bára naučila: dohoda z návrhu je tlačítko, které otevře Dohody', async () => {
  const openSection = vi.fn();
  const learned = await show(blockSamples.learnedWeek, openSection);

  const agreement = buttonNamed(learned, 'S Janou Horákovou si tykáme., Z mého návrhu · Jana Horáková · 28. 10.');
  expect(agreement).toBeDefined();
  await act(async () => agreement?.props.onPress());
  expect(openSection).toHaveBeenCalledExactlyOnceWith('agreements');
});

it('co se Bára naučila: odkaz je tlačítko, které otevře Dohody; původ, který aplikace nezná, slovo nemá', async () => {
  const openSection = vi.fn();
  const memory = { ...blockSamples.learnedWeek.slots.memories[1], origin: 'heard_somewhere' };
  const learned = await show({ type: 'learned_week', slots: { memories: [memory], agreements: [] } } as ConversationBlock, openSection);

  expect(textsOf(learned)).toContain('27. 10.');
  const link = buttonNamed(learned, 'Všechno, co jsem se naučila, je v Dohodách');
  expect(link).toBeDefined();
  await act(async () => link?.props.onPress());
  expect(openSection).toHaveBeenCalledExactlyOnceWith('agreements');
});
