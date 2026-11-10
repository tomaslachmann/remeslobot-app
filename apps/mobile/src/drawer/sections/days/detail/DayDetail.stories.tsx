import type { Meta, StoryObj } from '@storybook/react-native';
import { DayDetailView } from './DayDetailScreen';
import type { Day, DayState } from './useDay';

/**
 * Detail dne (#290, návrh 25a) nad daty v paměti, bez serveru: osa se zastávkami řemeslníka (tmavě)
 * a kroky Báry (světle), prázdný den, načítání a chyba.
 */
const noop = () => undefined;
const back = { label: 'Zpět na dny', title: 'Dny', onPress: noop };

const stop = (id: number, title: string, subtitle: string, date: string): Day['stops'][number] => ({ address: `visits/${id}`, kind: 'visits', title, subtitle, date, status: null, initial: null, origin: null, job: null });

const day: Day = {
  day: { date: '2026-10-29', things: 11, line: 'čtvrtek · 11 věcí' },
  stops: [stop(1, 'Svoboda · pokládka vinylu', 'Bubeneč', '2026-10-29T08:00:00+01:00'), stop(2, 'Horáková · zaměření', 'Dejvice', '2026-10-29T14:00:00+01:00')],
  steps: [
    { id: 'krok-1', kind: 'proposed', at: '2026-10-29T11:20:00+01:00' },
    { id: 'krok-2', kind: 'did', at: '2026-10-29T14:38:00+01:00' },
    { id: 'krok-3', kind: 'discarded', at: '2026-10-29T14:40:00+01:00' },
  ],
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<DayState>;

const meta = {
  title: 'Obrazovky/Šuplík · detail dne',
  component: DayDetailView,
  parameters: { layout: 'fullscreen' },
  args: { date: '2026-10-29', back, state: { ...settled, data: day } },
} satisfies Meta<typeof DayDetailView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Timeline: Story = { name: 'Osa dne' };
export const Quiet: Story = { name: 'Den bez čehokoli', args: { state: { ...settled, data: { day: { date: '2026-10-29', things: 0, line: 'čtvrtek · 0 věcí' }, stops: [], steps: [] } } } };
export const Loading: Story = { name: 'Načítá', args: { state: { ...settled, data: null, loading: true } } };
export const Failed: Story = { name: 'Chyba čtení', args: { state: { ...settled, data: null, failure: 'Nepodařilo se spojit se serverem. Zkus to znovu.' } } };
