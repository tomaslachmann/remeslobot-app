import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, byType, readableOf, renderNative, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { DateRow } from './dateRow/DateRow';
import { MonthGrid } from './month/MonthGrid';
import { monthWeeks } from './month/monthWeeks';
import { TimeSlot } from './timeSlot/TimeSlot';
import { WeekGrid } from './week/WeekGrid';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

const labels = (container: Awaited<ReturnType<typeof renderNative>>) => readableOf(container).map((node) => node.props.accessibilityLabel);

const weekdays = ['po', 'út', 'st', 'čt', 'pá', 'so', 'ne'];

it('termín dne: domluvený bez slova stavu, návrh se slovem „návrh“, čtečka celý termín najednou', async () => {
  const agreed = await renderNative(<TimeSlot start="7:30" end="14:00" title="Svoboda" detail="Pokládka" look="agreed" />);
  const proposed = await renderNative(<TimeSlot start="13:00" end="14:00" title="Horáková" look="proposed" />);

  expect(textsOf(agreed)).toEqual(['7:30', '14:00', 'Svoboda', 'Pokládka']);
  expect(labels(agreed)).toEqual(['od 7:30 do 14:00, Svoboda, Pokládka']);
  expect(textsOf(proposed)).toEqual(['13:00', '14:00', 'Horáková', 'návrh']);
  expect(labels(proposed)).toEqual(['od 13:00 do 14:00, Horáková, návrh']);
});

it('termín dne: čtečka dostane popisek bez oddělovače, když ho blok podá zvlášť', async () => {
  const slot = await renderNative(<TimeSlot start="7:30" end="14:00" title="Svoboda" detail="Pokládka · práce" spokenDetail="Pokládka, práce" look="agreed" />);

  expect(textsOf(slot)).toContain('Pokládka · práce');
  expect(labels(slot)).toEqual(['od 7:30 do 14:00, Svoboda, Pokládka, práce']);
});

it('termín člověka: avatar s iniciálou je pro oko, čtečka přečte jméno a místo jednou; volno jen od kdy (#602)', async () => {
  const slot = await renderNative(<TimeSlot start="7:30" end="14:00" title="Svoboda · Bubeneč" spokenTitle="Svoboda, Bubeneč" look="agreed" person={{ id: 'svoboda', initial: 'S' }} />);
  const free = await renderNative(<TimeSlot start="14:00" title="Volno do večera" look="free" />);

  expect(textsOf(slot)).toEqual(['7:30', '14:00', 'S', 'Svoboda · Bubeneč']);
  expect(labels(slot)).toEqual(['od 7:30 do 14:00, Svoboda, Bubeneč']);
  expect(textsOf(free)).toEqual(['14:00', 'Volno do večera']);
  expect(labels(free)).toEqual(['od 14:00, Volno do večera']);
});

it('termín člověka bez iniciály avatar nemá', async () => {
  const slot = await renderNative(<TimeSlot start="7:30" end="14:00" title="Svoboda" look="proposed" person={{ id: 'svoboda' }} />);

  expect(textsOf(slot)).toEqual(['7:30', '14:00', 'Svoboda', 'návrh']);
});

it('řádek s datem: čtečka přečte větu od bloku místo dlaždice a zkratek, bez popisku jen nadpis', async () => {
  const row = await renderNative(<DateRow when="today" tile={{ label: 'PO', number: '2' }} spoken="pondělí 2. listopadu, od 7:00 do 17:00" title="7:00–17:00" />);
  const visit = await renderNative(
    <DateRow when="earlier" tile={{ label: 'říj 26', number: '14', order: 'numberFirst' }} spoken="středa 14. října, Oprava prahu, práce" title="Oprava prahu" detail="práce" />,
  );

  expect(textsOf(row)).toEqual(['PO', '2', '7:00–17:00']);
  expect(labels(row)).toEqual(['pondělí 2. listopadu, od 7:00 do 17:00']);
  expect(textsOf(visit)).toEqual(['říj 26', '14', 'Oprava prahu', 'práce']);
  expect(labels(visit)).toEqual(['středa 14. října, Oprava prahu, práce']);
});

it('řádek s datem: popisek je nad hlavním řádkem a čtečka čte jen větu od bloku', async () => {
  const row = await renderNative(<DateRow when="earlier" tile={{ label: 'ÚT', number: '10' }} spoken="Čas zůstane, Horáková" caption="Čas zůstane" title="Horáková" />);

  expect(textsOf(row)).toEqual(['ÚT', '10', 'Čas zůstane', 'Horáková']);
  expect(labels(row)).toEqual(['Čas zůstane, Horáková']);
});

it('týden je obrázek: čtečka ho přeskočí celý i s legendou', async () => {
  const week = await renderNative(
    <WeekGrid legend={['agreed', 'proposed']} days={[{ key: '29', dayName: 'čt', dayNumber: '29', today: true, bars: [{ key: 'a', top: 0, height: 0.5, look: 'agreed' }] }]} />,
  );

  expect(textsOf(week)).toEqual(['čt', '29', 'domluveno', 'návrh']);
  expect(labels(week)).toEqual([]);
});

it('legenda týdne: nejdřív lidé se jménem, pak slova stavů; čtečka ji přeskočí (#602)', async () => {
  const week = await renderNative(
    <WeekGrid
      legend={['proposed']}
      people={[{ id: 'svoboda', name: 'Svoboda' }, { id: 'horakova', name: 'Horáková' }]}
      days={[{ key: '29', dayName: 'čt', dayNumber: '29', today: false, bars: [{ key: 'a', top: 0, height: 0.5, look: 'agreed', personId: 'svoboda' }] }]}
    />,
  );

  expect(textsOf(week)).toEqual(['čt', '29', 'Svoboda', 'Horáková', 'návrh']);
  expect(labels(week)).toEqual([]);
});

const monthDays = [
  { key: '1', number: '1', look: null, spoken: 'neděle 1. listopadu, nic v kalendáři' },
  { key: '2', number: '2', look: 'agreed', spoken: 'pondělí 2. listopadu, Svoboda od 7:30 do 16:00' },
] as const;

it('měsíc: zkratky dnů a větu pod mřížkou čtečka přeskočí, každý den přečte slovy', async () => {
  const month = await renderNative(<MonthGrid title="Listopad 2026" weekdays={weekdays} leadingBlanks={6} note="Co znamenají kolečka." reader="days" days={monthDays} />);

  expect(labels(month)).toEqual(['neděle 1. listopadu, nic v kalendáři', 'pondělí 2. listopadu, Svoboda od 7:30 do 16:00']);
  expect(textsOf(month)).toEqual(['Listopad 2026', 'po', 'út', 'st', 'čt', 'pá', 'so', 'ne', '1', '2', 'Co znamenají kolečka.']);
  expect(visibleToReaderOf(month).flatMap((node) => node.children)).not.toContain('Co znamenají kolečka.');
});

it('měsíc: s větou místo dnů čtečka dny přeskočí a přečte jen větu', async () => {
  const month = await renderNative(<MonthGrid title="Listopad 2026" weekdays={weekdays} leadingBlanks={6} note="Celý měsíc nic." reader="note" days={monthDays} />);

  expect(labels(month)).toEqual([]);
  expect(visibleToReaderOf(month).flatMap((node) => node.children)).toContain('Celý měsíc nic.');
});

it('měsíc: dny stojí v týdnech po sedmi pod svým dnem, poslední týden je doplněný prázdnými místy', async () => {
  const days = Array.from({ length: 30 }, (_, index) => index + 1);
  const weeks = monthWeeks(6, days);

  expect(weeks.map((week) => week.length)).toEqual([7, 7, 7, 7, 7, 7]);
  expect(weeks[0]).toEqual([null, null, null, null, null, null, 1]);
  expect(weeks[1]).toEqual([2, 3, 4, 5, 6, 7, 8]);
  expect(weeks[5]).toEqual([30, null, null, null, null, null, null]);

  const month = await renderNative(<MonthGrid title="Listopad 2026" weekdays={weekdays} leadingBlanks={6} note="Věta." reader="days" days={monthDays} />);
  const sunday = byLabel(month, monthDays[0].spoken);
  const monday = byLabel(month, monthDays[1].spoken);

  expect(sunday?.parent?.children).toHaveLength(7);
  expect(sunday?.parent?.children.indexOf(sunday)).toBe(6);
  expect(monday?.parent?.children).toHaveLength(7);
  expect(monday?.parent?.children.indexOf(monday)).toBe(0);
});

it('měsíc: měsíc, který končí v neděli, žádný týden navíc nemá', () => {
  expect(monthWeeks(0, Array.from({ length: 28 }, (_, index) => index))).toHaveLength(4);
});

it('rozbalitelný řádek dne a vybraný den měsíce říkají čtečce stav (rozbaleno / sbaleno), bez něj stav nemají (#606)', async () => {
  const closed = await renderNative(<DateRow when="today" tile={{ label: 'ČT', number: '29' }} spoken="čtvrtek 29. října" title="Svoboda 7:30" onPress={() => undefined} expanded={false} />);
  const open = await renderNative(<DateRow when="today" tile={{ label: 'ČT', number: '29' }} spoken="čtvrtek 29. října" title="Svoboda 7:30" onPress={() => undefined} expanded />);
  const plain = await renderNative(<DateRow when="today" tile={{ label: 'ČT', number: '29' }} spoken="čtvrtek 29. října" title="Svoboda 7:30" />);

  expect(byLabel(closed, 'čtvrtek 29. října')?.props.accessibilityState).toEqual({ expanded: false });
  expect(byLabel(open, 'čtvrtek 29. října')?.props.accessibilityState).toEqual({ expanded: true });
  expect(byLabel(plain, 'čtvrtek 29. října')?.props.accessibilityState).toBeUndefined();

  const selected = await renderNative(<MonthGrid title="Říjen" weekdays={weekdays} leadingBlanks={0} note="Věta." reader="days" days={[{ key: 'a', number: '1', look: 'agreed', spoken: 'den a', onPress: () => undefined, selected: true }, { key: 'b', number: '2', look: null, spoken: 'den b' }]} />);

  expect(byLabel(selected, 'den a')?.props.accessibilityState).toEqual({ expanded: true });
  expect(byLabel(selected, 'den b')?.props.accessibilityState).toBeUndefined();
});

it('měsíc: číslo dne se při velkém písmu nezvětšuje nad míru, do které se vejde do kruhu dne, a zůstane na jednom řádku', async () => {
  const month = await renderNative(<MonthGrid title="Listopad 2026" weekdays={weekdays} leadingBlanks={6} note="Věta." reader="days" days={monthDays} />);
  const numbers = byType(month, 'Text').filter((node) => ['1', '2'].includes(String(node.children[0])));

  expect(numbers.map((node) => [node.props.numberOfLines, node.props.maxFontSizeMultiplier])).toEqual([[1, 1.3], [1, 1.3]]);
});
