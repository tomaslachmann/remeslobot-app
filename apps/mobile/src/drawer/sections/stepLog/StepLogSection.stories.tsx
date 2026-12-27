import type { components } from '@remeslobot/contracts';
import type { Meta, StoryObj } from '@storybook/react-native';
import type { ReaderGender } from '@/session/useReaderGender';
import type { RecordsState } from '../../records/useRecords';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerSectionModule } from '../drawerSection';
import { StepEntryView } from './row/StepEntry';
import type { SilentDay } from './silence/useSilentDays';
import { StepLogList } from './StepLogContent';
import { stepLogSection } from './stepLogSection';
import type { DrawerStep, LoggedStep } from './useSteps';

/**
 * Přihrádka Co udělala Bára (#291, návrh 11h) v kostře přihrádky nad daty v paměti, bez serveru:
 * deník jako v návrhu, všechny druhy kroků, stavy zprávy, důvody stažení i zahození, výsledky
 * návrhu, neprošlé vrácení, neznámý druh, další stránka, prázdný stav a načítání. Deník čte
 * řemeslník bez rodu účtu („schválil jsi ty“), příběh řemeslnice v ženském rodě (#992).
 */
const noop = () => undefined;
const LATER = '2099-01-01T00:00:00.000000Z';

type Message = NonNullable<DrawerStep['message']>;

const horakova: NonNullable<DrawerStep['customer']> = {
  id: 'p-1',
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
  identifier: null,
};
const dvorak: NonNullable<DrawerStep['customer']> = { ...horakova, id: 'p-2', name: 'Petr Dvořák', name_forms: { genitive: 'Dvořáka', dative: 'Dvořákovi', accusative: 'Dvořáka', instrumental: 'Dvořákem' } };

let ids = 0;
const step = (at: string, overrides: Partial<LoggedStep>): LoggedStep => ({
  id: `s-${++ids}`,
  kind: 'did',
  at: `2026-11-09T${at}:00+01:00`,
  command: null,
  command_outcome: null,
  proposal: null,
  room_id: 'room-1',
  customer: horakova,
  message: null,
  undoable: false,
  dayCount: null,
  ...overrides,
});
const message = (overrides: Partial<Message>): Message => ({ id: `m-${ids}`, room_id: 'room-1', channel: 'email', template: null, status: 'sent', status_reason: null, undo_until: null, ...overrides });
const approved = { id: 'n-1', type: 'approval', outcome: 'approved' } as const;
const reply = (at: string, overrides: Partial<Message>) => step(at, { command: 'customer_reply', proposal: approved, message: message(overrides) });

/**
 * Deník jako na obrazovce 11h: odeslaná nabídka, čekající e-mail s „Vrátit“, zahozený návrh, navržený
 * termín a vrácená připomínka. Dnešek má jedenáct kroků, zbytek je na další stránce („Dnes · 11 kroků“).
 */
const design: LoggedStep[] = [
  ...[
    reply('15:07', { status: 'delivered' }),
    reply('14:40', { status: 'queued', undo_until: LATER }),
    step('07:20', { kind: 'discarded', proposal: { id: 'n-2', type: 'approval', outcome: 'declined' }, customer: dvorak }),
    step('07:15', { kind: 'proposed', command: 'confirm_appointment', proposal: { id: 'n-3', type: 'question', outcome: null } }),
    step('07:14', { customer: dvorak, message: message({ status: 'undone' }) }),
  ].map((today) => ({ ...today, dayCount: 11 })),
  { ...step('16:30', { command: 'set_weekend_reminders', customer: undefined, room_id: null, dayCount: 1 }), at: '2026-11-05T16:30:00+01:00' },
];

const statuses: components['schemas']['OutboundStatus'][] = ['queued', 'dispatching', 'sent', 'delivered', 'read', 'failed', 'unknown', 'undone', 'withdrawn'];
const withdrawalReasons = ['customer_wrote', 'expired', 'past_valid_until', 'appointment_not_agreed', 'initiated_limit', 'initiation_closed', 'room_unassigned', 'silent_mode', 'reply_shown_first', null];
const failures: components['schemas']['Outcome'][] = ['rejected', 'rejected_hard_limit', 'rejected_signature', 'conflict'];
const settlements: (components['schemas']['SettlementOutcome'] | null)[] = [null, 'approved', 'declined', 'answered', 'withdrawn', 'failed'];

const settled = { count: null, loading: false, failure: null, retry: noop, hasMore: false, moreFailed: false, loadMore: noop } satisfies Partial<RecordsState<LoggedStep>>;

const sectionOf = (records: RecordsState<LoggedStep>, failure: string | null = null, reader: ReaderGender = null, silent: readonly SilentDay[] = []): DrawerSectionModule => ({
  ...stepLogSection,
  Content: function StoryContent() {
    return (
      <StepLogList
        records={records}
        silent={silent}
        today="2026-11-09"
        entry={(shown) => <StepEntryView key={shown.id} step={shown} reader={reader} onOpen={noop} failure={failure} {...(shown.message?.undo_until ? { onUndo: noop } : {})} />}
      />
    );
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Co udělala Bára',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf({ ...settled, rows: design }) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, rows: LoggedStep[] | null, overrides: Partial<RecordsState<LoggedStep>> = {}, failure: string | null = null): Story => ({
  name,
  args: { section: sectionOf({ ...settled, rows, ...overrides }, failure) },
});

export const Design: Story = { name: 'Jako v návrhu' };
export const MessageStatuses = storyOf(
  'Odeslala: každý stav zprávy',
  statuses.map((status) => reply('12:00', { status, undo_until: status === 'queued' ? LATER : null, status_reason: status === 'withdrawn' ? 'customer_wrote' : null })),
);
export const Withdrawn = storyOf(
  'Stažená zpráva: každý důvod',
  withdrawalReasons.map((reason) => step('09:00', { message: message({ status: 'withdrawn', status_reason: reason }) })),
);
export const Proposed = storyOf(
  'Navrhla: každý výsledek návrhu',
  settlements.map((outcome) => step('08:00', { kind: 'proposed', proposal: { id: 'n-4', type: 'approval', outcome } })),
);
export const Discarded = storyOf('Zahodila: každý důvod', [
  ...failures.map((outcome) => step('07:00', { kind: 'discarded', command: 'change_price_list_item_price', command_outcome: outcome, customer: undefined })),
  step('06:50', { kind: 'discarded', proposal: { id: 'n-5', type: 'notice', outcome: 'withdrawn' } }),
  step('06:40', { kind: 'discarded', customer: undefined, room_id: null }),
]);
/** Co řádek říká o tom, kdo čte, v ženském rodě: schválila, zamítla, odpověděla, vrátila, vypnula. */
export const ReadByHer: Story = {
  name: 'Čte řemeslnice',
  args: {
    section: sectionOf(
      {
        ...settled,
        rows: [
          ...design,
          ...settlements.map((outcome) => step('08:00', { kind: 'proposed', proposal: { id: 'n-4', type: 'approval', outcome } })),
          step('09:00', { message: message({ status: 'withdrawn', status_reason: 'initiation_closed' }) }),
        ],
      },
      null,
      'female',
    ),
  },
};
/** Potvrzení položky ceníku (#1552): provedené, navržené i zamítnuté má stejný název, ikonu ceníku (zahozený řádek ikonu nemá), cenu neříká; karta položek z fotky (#63) je tentýž krok. */
export const PriceListItem = storyOf('Uložení do ceníku', [
  step('11:00', { command: 'confirm_price_list_item', proposal: { id: 'n-6', type: 'approval', outcome: 'approved' }, customer: undefined }),
  step('10:50', { kind: 'proposed', command: 'confirm_price_list_item', proposal: { id: 'n-7', type: 'approval', outcome: 'declined' }, customer: undefined }),
  step('10:40', { kind: 'discarded', command: 'confirm_price_list_item', proposal: { id: 'n-8', type: 'approval', outcome: 'declined' }, customer: undefined }),
  step('10:30', { command: 'confirm_price_list_items', proposal: { id: 'n-9', type: 'approval', outcome: 'approved' }, customer: undefined }),
]);
/** Zákaz kontaktu (#1038): zapnutí a zrušení jsou kroky bez zprávy a návrhu pojmenované podle `change`; zpráva stažená kvůli zákazu řekne proč. */
export const ContactRefusal = storyOf('Zákaz kontaktu', [
  step('12:10', { change: 'contact_allowed' }),
  step('11:40', { message: message({ status: 'withdrawn', status_reason: 'contact_refused' }) }),
  step('11:30', { change: 'contact_refused' }),
]);
/** Náklady (#1549): krok nese výčet nákladu; „Vrátit“ je, když to server dovolí, a vrácený zápis řekne, že je náklad zrušený. */
const trip = (cancelled: boolean) => ({ id: 'c-1', text: '2 000 Kč, cesta, Koupelna Horákovi', cancelled });
export const Costs = storyOf('Náklady', [
  step('16:20', { change: 'cost_cancelled', cost: trip(true), undoable: true, room_id: null, customer: undefined }),
  step('16:10', { change: 'cost_receipt_attached', cost: trip(true), room_id: null, customer: undefined }),
  step('16:00', { change: 'cost_recorded', cost: trip(true), room_id: null, customer: undefined }),
  step('15:50', { change: 'cost_corrected', cost: { id: 'c-2', text: '450 Kč, parkování, režie', cancelled: false }, room_id: null, customer: undefined }),
]);
export const UndoRefused = storyOf('Vrácení neprošlo', [reply('14:40', { status: 'dispatching' })], {}, 'Už je na cestě k zákazníkovi, vrátit ji nejde.');
export const Unknown = storyOf('Neznámý druh a příkaz', [{ ...step('10:00', { command: 'brand_new_command', customer: { ...horakova, name_forms: null } }), kind: 'thought' } as unknown as LoggedStep]);
const silentDecision = { id: 'd-1', at: '2026-11-09T11:00:00+01:00', kind: 'silent', reason: 'waiting_for_customer', note: null, revisit_at: null, subject_type: 'room', subject_id: 'room-1', room_id: 'room-1', customer: horakova };
const silence: SilentDay[] = [
  { date: '2026-11-09', considered: 3, silent: 2, decisions: [{ ...silentDecision, id: 'd-2', at: '2026-11-09T18:30:00+01:00', kind: 'revisit', reason: 'outside_hours', revisit_at: '2026-11-10T09:00:00+01:00' }, silentDecision] },
  { date: '2026-11-07', considered: 1, silent: 1, decisions: [{ ...silentDecision, id: 'd-3', at: '2026-11-07T10:00:00+01:00', reason: 'nothing_new', subject_type: 'company', room_id: undefined, customer: undefined }] },
];
const thought = { cues: [{ kind: 'event', due_at: '2026-11-09T15:00:00+01:00', event: null }], agreement: { id: 'v-1', rule_id: 'r-1', sentence: 'Nabídky urguj po pěti dnech.' }, decision: null };
/** Proč se Bára ozvala a neozvala (#197): krok z myšlení s podnětem a dohodou, mlčení složené za den. */
export const Thinking: Story = {
  name: 'Proč se ozvala a mlčela',
  args: { section: sectionOf({ ...settled, rows: [{ ...design[2], thinking: thought }, ...design.slice(3)] }, null, null, silence) },
};
export const More = storyOf('S další stránkou', design.slice(0, 2), { hasMore: true });
export const Empty = storyOf('Bez kroků', []);
export const Loading = storyOf('Načítá', null, { loading: true });
