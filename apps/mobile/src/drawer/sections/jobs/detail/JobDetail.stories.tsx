import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { memoryRecords, memoryRow } from '../../../records/memories/memoryFixtures';
import { JobDetailView } from './JobDetailScreen';
import type { Job, JobState } from './useJob';

/**
 * Detail zakázky (#914, #950, návrh 25b) nad daty v paměti, bez serveru a navigace: hlavička
 * s odznakem (věta stavu, nebo slovo stavu) a datem založení nad názvem, návštěvy jako kroky
 * „Co si pamatuju“ o zakázce a zákaznici (#285) a „Do místnosti“. Peníze, doklady a fotky z návrhu
 * přijdou se svými tickety (TODO v `JobDetailScreen.tsx`).
 */
const noop = () => undefined;

const visit = (id: number, starts_at: string, ends_at: string) => ({ address: `visits/${id}`, starts_at, ends_at });

const floor: Job = {
  address: 'jobs/1',
  title: 'Podlaha 2026',
  status: 'in_progress',
  close_reason: null,
  close_note: null,
  job_site_address: 'Na Ořechovce 14',
  created_at: '2026-10-29T15:05:00+01:00',
  customer: { address: 'people/1', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' } },
  sentence: null,
  progress: null,
  quoted_at: null,
  muted: false,
  contacts: [],
  visits_count: 2,
  visits: [visit(2, '2026-11-08T08:00:00+01:00', '2026-11-09T15:00:00+01:00'), visit(1, '2026-10-29T14:00:00+01:00', '2026-10-29T15:00:00+01:00')],
  room_id: 'room-1',
  work_balance: null,
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<JobState>;

/** Paměť k zakázce i k zákaznici, od nejnovější: od kolegy, prošlá a vlastní. */
const remembered = [
  memoryRow(3, 'Chce šedý vinyl, i do chodby.', 'said', '2026-10-29T15:00:00+01:00', { author: { you: false, name: 'Pavel', gender: 'male' } }),
  memoryRow(2, 'Klíče jsou do pátku u sousedky.', 'from_customer', '2026-10-28T10:00:00+01:00', { valid_until: '2026-10-31T18:00:00+01:00' }),
  memoryRow(1, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00', { author: { you: true, name: null, gender: null } }),
];

const meta = {
  title: 'Obrazovky/Šuplík · detail zakázky',
  component: JobDetailView,
  parameters: { layout: 'fullscreen' },
  args: { now: new Date(2026, 10, 10), back: { label: 'Zpět na zakázky', title: 'Zakázky', onPress: noop }, onOpenRoom: noop, state: { ...settled, data: floor }, memories: memoryRecords([]) },
} satisfies Meta<typeof JobDetailView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: JobState): Story => ({ name, args: { state } });

export const Open: Story = { name: 'Rozdělaná s návštěvami' };
export const Remembered: Story = { name: 'S pamětí zakázky i zákaznice', args: { memories: memoryRecords(remembered) } };
export const MoreRemembered: Story = { name: 'Paměť na víc stránek', args: { memories: memoryRecords(remembered, { hasMore: true }) } };
export const WaitingOnCustomer = storyOf('Čeká na zákaznici', { ...settled, data: { ...floor, status: 'quoted', sentence: 'waiting_on_customer', quoted_at: '2026-10-29T16:00:00+01:00' } });
export const WaitingOnCustomerUnnamed = storyOf('Čeká na zákazníka bez tvaru jména', {
  ...settled,
  data: { ...floor, status: 'quoted', sentence: 'waiting_on_customer', customer: { ...floor.customer, short_name: null, initial: null, name_forms: null } },
});
export const Proposed = storyOf('Navržený termín', { ...settled, data: { ...floor, status: 'enquiry', sentence: 'proposed', visits_count: 0, visits: [] } });
export const WaitingOnYou = storyOf('Čeká na tebe', { ...settled, data: { ...floor, status: 'agreed', sentence: 'waiting_on_you' } });
export const ManyVisits = storyOf('Víc návštěv, než server poslal', { ...settled, data: { ...floor, visits_count: 27 } });
export const NoVisits = storyOf('Bez návštěv', { ...settled, data: { ...floor, status: 'quoted', visits_count: 0, visits: [] } });
export const NoRoom = storyOf('Zákazník ještě nenapsal', { ...settled, data: { ...floor, status: 'enquiry', visits_count: 0, visits: [], room_id: null } });
export const Lost = storyOf('Ztracená', { ...settled, data: { ...floor, status: 'lost', visits_count: 0, visits: [] } });
export const LastYear = storyOf('Loňská', { ...settled, data: { ...floor, status: 'completed', created_at: '2025-10-29T15:05:00+01:00', visits_count: 1, visits: [visit(1, '2025-12-30T08:00:00+01:00', '2026-01-02T15:00:00+01:00')] } });
export const Loading = storyOf('Načítá', { ...settled, data: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, data: null, failure: networkFailure.message });
