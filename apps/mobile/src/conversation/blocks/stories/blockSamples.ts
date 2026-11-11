import type { ConversationBlock } from '@/conversation/blocks/blockModule';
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

const svoboda = (start: string, end: string) => part('Petr Svoboda', start, end, { customer_short: 'Svoboda', job: 'Pokládka, 2. den' });
const horakova = (start: string, end: string) =>
  part('Jana Horáková', start, end, { customer_short: 'Horáková', kind: 'survey', state: 'awaiting_customer', job: 'Podlaha 2026' });

/** Bloky z návrhu 7f s daty, jak je posílá server; dnešek firmy je čtvrtek 29. října 2026. */
export const sampleToday = '2026-10-29';

export const blockSamples = {
  day: {
    type: 'schedule_day',
    slots: { date: '2026-10-30', appointments: [svoboda('2026-10-30T07:30', '2026-10-30T14:00'), horakova('2026-10-30T15:00', '2026-10-30T16:00')] },
  },
  week: {
    type: 'schedule_week',
    slots: {
      from: '2026-10-26',
      to: '2026-11-01',
      appointments: [
        part('Jan Kučera', '2026-10-27T09:00', '2026-10-27T10:00', { state: 'awaiting_tradesman', kind: 'survey' }),
        svoboda('2026-10-29T08:00', '2026-10-29T12:00'),
        horakova('2026-10-29T13:00', '2026-10-29T14:00'),
        svoboda('2026-10-30T07:30', '2026-10-30T16:00'),
      ],
    },
  },
  month: {
    type: 'schedule_month',
    slots: {
      month: '2026-11',
      appointments: [svoboda('2026-11-02T07:30', '2026-11-02T16:00'), horakova('2026-11-03T13:00', '2026-11-03T14:00'), svoboda('2026-11-05T07:30', '2026-11-05T16:00')],
    },
  },
  freeTime: {
    type: 'free_time',
    slots: {
      from: '2026-11-02',
      to: '2026-11-04',
      windows: [
        { start: '2026-11-02T07:00:00+01:00', end: '2026-11-02T17:00:00+01:00' },
        { start: '2026-11-03T11:00:00+01:00', end: '2026-11-03T17:00:00+01:00' },
      ],
      unknown: ['busy_time', 'absence'],
    },
  },
  visits: {
    type: 'visits',
    slots: {
      customer: 'Tomáš Malý',
      customer_short: 'Malý',
      visits: [
        part('Tomáš Malý', '2026-10-14T08:00', '2026-10-14T10:30', { customer_short: 'Malý', job: 'Oprava prahu' }),
        part('Tomáš Malý', '2025-06-03T08:00', '2025-06-03T16:00', { customer_short: 'Malý', job: 'Pokládka · koupelna' }),
      ],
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
    },
  },
} as const satisfies Record<string, ConversationBlock>;
