import type { Meta, StoryObj } from '@storybook/react-native';
import { weekdaysFromMonday } from '../../time/weekdays';
import { RowGroup } from '../drawer/rowGroup/RowGroup';
import { StoryPage, StorySection } from '../stories/StorySection';
import { DateRow } from './dateRow/DateRow';
import { MonthGrid } from './month/MonthGrid';
import { TimeSlot } from './timeSlot/TimeSlot';
import { WeekGrid } from './week/WeekGrid';

const meta = { title: 'Kalendář/Části bloků', component: TimeSlot, args: { start: '13:00', end: '14:00', title: 'Horáková', detail: 'Podlaha 2026 · zaměření', look: 'agreed' } } satisfies Meta<
  typeof TimeSlot
>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Části, ze kterých se skládají bloky kalendáře v rozhovoru (návrh 7f, #531). Návrh je kreslí
 * jen uvnitř bloků; tady jsou zvlášť ke schválení: termín dne, řádek s datem, týden a měsíc.
 */
export const Parts: Story = {
  name: 'Části z návrhu 7f',
  render: () => (
    <StoryPage>
      <StorySection title="Termín dne · domluvený a návrh" layout="column">
        <RowGroup>
          <TimeSlot start="7:30" end="14:00" title="Svoboda" detail="Pokládka, 2. den · práce" spokenDetail="Pokládka, 2. den, práce" look="agreed" />
          <TimeSlot start="15:00" end="16:00" title="Horáková" detail="Podlaha 2026 · zaměření" spokenDetail="Podlaha 2026, zaměření" look="proposed" />
        </RowGroup>
      </StorySection>
      <StorySection title="Řádek s datem · volné okno a návštěva" layout="column">
        <RowGroup>
          <DateRow when="today" tile={{ label: 'PO', number: '2' }} spoken="pondělí 2. listopadu, od 7:00 do 17:00" title="7:00–17:00" />
          <DateRow when="earlier" tile={{ label: 'říj 26', number: '14', order: 'numberFirst' }} spoken="středa 14. října, Oprava prahu, práce, od 8:00 do 10:30" title="Oprava prahu" detail="práce · 8:00–10:30" />
          <DateRow when="earlier" tile={{ label: 'ÚT', number: '10' }} spoken="Čas zůstane, Horáková, Podlaha, zaměření, úterý 10. listopadu, od 9:00 do 10:00" caption="Čas zůstane" title="Horáková · Podlaha · zaměření" detail="út 10. 11. · 9:00–10:00" />
        </RowGroup>
      </StorySection>
      <StorySection title="Týden" layout="column">
        <RowGroup>
          <WeekGrid
            legend={['agreed', 'proposed']}
            days={[
              { key: '26', dayName: 'po', dayNumber: '26', today: false, bars: [] },
              { key: '27', dayName: 'út', dayNumber: '27', today: false, bars: [{ key: 'd', top: 0.2, height: 0.1, look: 'proposed' }] },
              { key: '28', dayName: 'st', dayNumber: '28', today: false, bars: [] },
              { key: '29', dayName: 'čt', dayNumber: '29', today: true, bars: [{ key: 'a', top: 0.1, height: 0.4, look: 'agreed' }, { key: 'b', top: 0.6, height: 0.1, look: 'proposed' }] },
              { key: '30', dayName: 'pá', dayNumber: '30', today: false, bars: [{ key: 'c', top: 0.05, height: 0.85, look: 'agreed' }] },
              { key: '31', dayName: 'so', dayNumber: '31', today: false, bars: [] },
              { key: '1', dayName: 'ne', dayNumber: '1', today: false, bars: [] },
            ]}
          />
        </RowGroup>
      </StorySection>
      <StorySection title="Měsíc" layout="column">
        <RowGroup>
          <MonthGrid
            title="Listopad 2026"
            weekdays={weekdaysFromMonday}
            leadingBlanks={6}
            note="Plná kolečka jsou potvrzené zakázky, obrys je návrh."
            reader="days"
            days={Array.from({ length: 30 }, (_, index) => ({
              key: String(index + 1),
              number: String(index + 1),
              look: [1, 4, 5].includes(index) ? ('agreed' as const) : index === 2 ? ('proposed' as const) : null,
              spoken: `${index + 1}. listopadu`,
            }))}
          />
        </RowGroup>
      </StorySection>
    </StoryPage>
  ),
};

export const Playground: Story = { name: 'Jeden termín' };
