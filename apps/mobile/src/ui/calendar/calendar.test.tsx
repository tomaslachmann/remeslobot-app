import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../testSupport/renderNative';
import { DateRow } from './dateRow/DateRow';
import { MonthGrid } from './month/MonthGrid';
import { TimeSlot } from './timeSlot/TimeSlot';
import { WeekGrid } from './week/WeekGrid';

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

const labels = (container: Awaited<ReturnType<typeof renderNative>>) => readableOf(container).map((node) => node.props.accessibilityLabel);

it('termín dne: domluvený bez slova stavu, návrh se slovem „návrh“, čtečka celý termín najednou', async () => {
  const agreed = await renderNative(<TimeSlot start="7:30" end="14:00" title="Svoboda" detail="Pokládka" look="agreed" />);
  const proposed = await renderNative(<TimeSlot start="13:00" end="14:00" title="Horáková" look="proposed" />);

  expect(textsOf(agreed)).toEqual(['7:30', '14:00', 'Svoboda', 'Pokládka']);
  expect(labels(agreed)).toEqual(['od 7:30 do 14:00, Svoboda, Pokládka']);
  expect(textsOf(proposed)).toEqual(['13:00', '14:00', 'Horáková', 'návrh']);
  expect(labels(proposed)).toEqual(['od 13:00 do 14:00, Horáková, návrh']);
});

it('řádek s datem: čtečka přečte datum slovy místo dlaždice, bez popisku jen nadpis', async () => {
  const row = await renderNative(<DateRow when="today" tile={{ label: 'PO', number: '2' }} spokenDate="pondělí 2. listopadu" title="7:00–17:00" />);
  const visit = await renderNative(
    <DateRow when="earlier" tile={{ label: 'říj 26', number: '14', order: 'numberFirst' }} spokenDate="středa 14. října" title="Oprava prahu" detail="práce" />,
  );

  expect(labels(row)).toEqual(['pondělí 2. listopadu, 7:00–17:00']);
  expect(textsOf(visit)).toEqual(['říj 26', '14', 'Oprava prahu', 'práce']);
  expect(labels(visit)).toEqual(['středa 14. října, Oprava prahu, práce']);
});

it('týden je obrázek: čtečka ho přeskočí celý i s legendou', async () => {
  const week = await renderNative(
    <WeekGrid legend={['agreed', 'proposed']} days={[{ key: '29', dayName: 'čt', dayNumber: '29', today: true, bars: [{ key: 'a', top: 0, height: 0.5, look: 'agreed' }] }]} />,
  );

  expect(textsOf(week)).toEqual(['čt', '29', 'domluveno', 'návrh']);
  expect(labels(week)).toEqual([]);
});

it('měsíc: zkratky dnů a legendu čtečka přeskočí, každý den přečte slovy', async () => {
  const month = await renderNative(
    <MonthGrid
      title="Listopad 2026"
      weekdays={['po', 'út', 'st', 'čt', 'pá', 'so', 'ne']}
      leadingBlanks={6}
      legend={['agreed']}
      days={[
        { key: '1', number: '1', look: null, spoken: 'neděle 1. listopadu, volno' },
        { key: '2', number: '2', look: 'agreed', spoken: 'pondělí 2. listopadu, Svoboda 7:30' },
      ]}
    />,
  );

  expect(labels(month)).toEqual(['neděle 1. listopadu, volno', 'pondělí 2. listopadu, Svoboda 7:30']);
  expect(textsOf(month)).toEqual(['Listopad 2026', 'po', 'út', 'st', 'čt', 'pá', 'so', 'ne', '1', '2', 'domluveno']);
});
