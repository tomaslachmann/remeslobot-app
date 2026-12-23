import type { BlockSlots, ConversationBlock } from '@/conversation/blocks/blockModule';
import type { AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';

/** Část termínu jako ze serveru (`ScheduleSlots`), čas v pásmu firmy (Praha, zima +01:00). */
export function part(customer: string | null, start: string, end: string, overrides: Partial<AppointmentPart> = {}): AppointmentPart {
  return {
    appointment_id: `appointment-${customer ?? 'nikdo'}-${start}`,
    start: `${start}:00+01:00`,
    end: `${end}:00+01:00`,
    kind: 'work',
    state: 'agreed',
    customer,
    job: 'Pokládka vinylu',
    ...overrides,
  };
}

/** Lidé z návrhu 7f: ID z API dá barvu (`personColor`), iniciála avatar a místo realizace lokalitu. */
const people = {
  svoboda: { person_id: '0192f0c1-7a3e-7000-8000-000000000001', initial: 'S', customer_short: 'Svoboda', place: 'Bubenečská 12, Praha 6' },
  horakova: { person_id: '0192f0c1-7a3e-7000-8000-000000000003', initial: 'H', customer_short: 'Horáková' },
  kucera: { person_id: '0192f0c1-7a3e-7000-8000-000000000002' },
  kucerova: { person_id: '0192f0c1-7a3e-7000-8000-000000000005', initial: 'K', customer_short: 'Kučerová' },
  maly: { person_id: '0192f0c1-7a3e-7000-8000-000000000004', initial: 'M', customer_short: 'Malý' },
} as const;

const svoboda = (start: string, end: string) => part('Petr Svoboda', start, end, { ...people.svoboda, job: 'Pokládka, 2. den' });
const horakova = (start: string, end: string) => part('Jana Horáková', start, end, { ...people.horakova, kind: 'survey', state: 'awaiting_customer', job: 'Podlaha 2026' });

/** Část, jak ji posílal server před #602: bez člověka, iniciály a místa. */
const withoutPerson = ({ person_id: _person, initial: _initial, place: _place, ...rest }: AppointmentPart): AppointmentPart => rest;

const day: BlockSlots<'schedule_day'> = {
  date: '2026-10-30',
  appointments: [svoboda('2026-10-30T07:30', '2026-10-30T14:00'), horakova('2026-10-30T15:00', '2026-10-30T16:00')],
  free: [
    { start: '2026-10-30T14:00:00+01:00', end: '2026-10-30T15:00:00+01:00', extent: 'part' },
    { start: '2026-10-30T16:00:00+01:00', end: '2026-10-30T17:00:00+01:00', extent: 'until_end' },
  ],
};

const week: BlockSlots<'schedule_week'> = {
  from: '2026-10-26',
  to: '2026-11-01',
  appointments: [
    part('Jan Kučera', '2026-10-27T09:00', '2026-10-27T10:00', { ...people.kucera, state: 'awaiting_tradesman', kind: 'survey' }),
    svoboda('2026-10-29T08:00', '2026-10-29T12:00'),
    horakova('2026-10-29T13:00', '2026-10-29T14:00'),
    svoboda('2026-10-30T07:30', '2026-10-30T16:00'),
  ],
};

/** Bloky z návrhu 7f s daty, jak je posílá server; dnešek firmy je čtvrtek 29. října 2026. */
export const sampleToday = '2026-10-29';

export const blockSamples = {
  day: { type: 'schedule_day', slots: day },
  dayWithoutPeople: { type: 'schedule_day', slots: { date: day.date, appointments: [...day.appointments.map(withoutPerson), part(null, '2026-10-30T17:00', '2026-10-30T18:00')] } },
  week: { type: 'schedule_week', slots: week },
  weekWithoutPeople: { type: 'schedule_week', slots: { ...week, appointments: week.appointments.map(withoutPerson) } },
  month: {
    type: 'schedule_month',
    slots: {
      month: '2026-11',
      appointments: [svoboda('2026-11-02T07:30', '2026-11-02T16:00'), horakova('2026-11-03T13:00', '2026-11-03T14:00'), svoboda('2026-11-05T07:30', '2026-11-05T16:00')],
    },
  },
  /** Měsíc, ve kterém má 5. 11. tři termíny: klepnutí na den ho rozbalí pod mřížkou (#606). */
  monthWithBusyDay: {
    type: 'schedule_month',
    slots: {
      month: '2026-11',
      appointments: [svoboda('2026-11-02T07:30', '2026-11-02T16:00'), svoboda('2026-11-05T07:30', '2026-11-05T14:00'), horakova('2026-11-05T15:00', '2026-11-05T16:00'), part('Eva Kučerová', '2026-11-05T17:00', '2026-11-05T17:30', { ...people.kucerova, kind: 'survey', state: 'awaiting_customer' })],
    },
  },
  freeTime: {
    type: 'free_time',
    slots: {
      from: '2026-11-02',
      to: '2026-11-04',
      windows: [
        { start: '2026-11-02T07:00:00+01:00', end: '2026-11-02T17:00:00+01:00', extent: 'whole_day' },
        { start: '2026-11-03T11:00:00+01:00', end: '2026-11-03T17:00:00+01:00', extent: 'until_end' },
        { start: '2026-11-04T07:00:00+01:00', end: '2026-11-04T17:00:00+01:00', extent: 'whole_day' },
      ],
      unknown: ['busy_time', 'absence'],
      appointments: [part('Eva Kučerová', '2026-11-03T08:00', '2026-11-03T11:00', { ...people.kucerova, kind: 'survey', state: 'awaiting_customer' })],
    },
  },
  visits: {
    type: 'visits',
    slots: {
      customer: 'Tomáš Malý',
      customer_short: 'Malý',
      person_id: people.maly.person_id,
      initial: 'M',
      total: 2,
      visits: [
        part('Tomáš Malý', '2026-10-14T08:00', '2026-10-14T10:30', { ...people.maly, job: 'Oprava prahu' }),
        part('Tomáš Malý', '2025-06-03T08:00', '2025-06-03T16:00', { ...people.maly, job: 'Pokládka · koupelna' }),
      ],
    },
  },
  /** Návštěvy ze staršího serveru: bez ID, iniciály a celkového počtu, plný strop. */
  visitsWithoutPerson: {
    type: 'visits',
    slots: {
      customer: 'Tomáš Malý',
      visits: Array.from({ length: 20 }, (_, index) => part('Tomáš Malý', `2026-09-${String(index + 1).padStart(2, '0')}T08:00`, `2026-09-${String(index + 1).padStart(2, '0')}T09:00`)),
    },
  },
  learnedWeek: {
    type: 'learned_week',
    slots: {
      memories: [
        { address: 'memories/0192f0c1-7a3e-7000-8000-000000000001', text: 'Zvonit dvakrát, mají psa.', about: 'Jana Horáková', origin: 'from_customer', remembered_at: '2026-10-26T09:12:00+01:00' },
        { address: 'memories/0192f0c1-7a3e-7000-8000-000000000002', text: 'Kolínko je přechodová lišta.', about: null, origin: 'said', remembered_at: '2026-10-27T17:40:00+01:00' },
        { address: 'memories/0192f0c1-7a3e-7000-8000-000000000003', text: 'Klíče od Pokládky vinylu jsou u sousedky.', about: 'Pokládka vinylu', origin: 'observed', remembered_at: '2026-10-29T08:05:00+01:00' },
      ],
      agreements: [{ id: '0192f0c1-7a3e-7000-8000-000000000011', sentence: 'S Janou Horákovou si tykáme.', scope: 'Jana Horáková', agreed_at: '2026-10-28T10:00:00+01:00' }],
    },
  },
  /** Čtyři dvojice jméno a hlas, jak je posílá server; ukázky jsou zatím prázdné (TODO(#18)). */
  assistantPairs: {
    type: 'assistant_pairs',
    slots: {
      pairs: [
        { key: 'bara', name: 'Bára', gender: 'female', voice: 'ženský hlas', description: 'klidná, vlídná', sample_url: null },
        { key: 'eva', name: 'Eva', gender: 'female', voice: 'ženský hlas', description: 'rázná, rychlá', sample_url: null },
        { key: 'tomas', name: 'Tomáš', gender: 'male', voice: 'mužský hlas', description: 'klidný, hluboký', sample_url: null },
        { key: 'petr', name: 'Petr', gender: 'male', voice: 'mužský hlas', description: 'věcný, stručný', sample_url: null },
      ],
    },
  },
  handoverProtocol: { type: 'handover_protocol', slots: { protocol_id: '0192f0c1-7a3e-7000-8000-000000000021', job: 'Pokládka · koupelna' } },
} as const satisfies Record<string, ConversationBlock>;
