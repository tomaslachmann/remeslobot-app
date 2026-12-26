import type { Meta, StoryObj } from '@storybook/react-native';
import type { ComponentProps } from 'react';
import { networkFailure } from '@/api/rejection';
import { memoryRecords, memoryRow } from '../../../records/memories/memoryFixtures';
import { balanceOf, costRow } from './balance/balanceFixtures';
import { jobMoneyOf } from './money/jobMoneyFixtures';
import { CostsList } from './balance/JobCosts';
import { paperRow } from '../../../records/papers/paperFixtures';
import { PapersList } from '../../../records/papers/Papers';
import { JobDetailView } from './JobDetailScreen';
import type { Job, JobState } from './useJob';

/**
 * Detail zakázky (#914, #950, návrh 25b) nad daty v paměti, bez serveru a navigace: hlavička
 * s odznakem (věta stavu, nebo slovo stavu) a datem založení nad názvem, návštěvy jako kroky
 * „Co si pamatuju“ o zakázce a zákaznici (#285) a „Do místnosti“. Doklady zakázky jsou pod kroky; peníze a fotky z návrhu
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
  money: null,
  handover_protocol: null,
};

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<JobState>;

/** Paměť k zakázce i k zákaznici, od nejnovější: od kolegy, prošlá a vlastní. */
const remembered = [
  memoryRow(3, 'Chce šedý vinyl, i do chodby.', 'said', '2026-10-29T15:00:00+01:00', { author: { you: false, name: 'Pavel', gender: 'male' } }),
  memoryRow(2, 'Klíče jsou do pátku u sousedky.', 'from_customer', '2026-10-28T10:00:00+01:00', { valid_until: '2026-10-31T18:00:00+01:00' }),
  memoryRow(1, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00', { author: { you: true, name: null, gender: null } }),
];

/** Náklady zakázky z výpisu `costs`: hotový, bez dokladu a k upřesnění. */
const spent = [
  costRow(3, 'Lepidlo a lišty', 124_500, 'missing_receipt'),
  costRow(2, 'Parkování', null, 'needs_clarification', ['total']),
  costRow(1, 'Vinyl 24 m²', 2_100_000, 'complete'),
];

type Records = ReturnType<typeof memoryRecords>;
type Props = Omit<ComponentProps<typeof JobDetailView>, 'costs' | 'papers'> & { costs: Records; papers: Records };

/** Náklady a dokumenty jsou v `args` jako data a prvky Reactu vznikají až tady: prvky v `args` Storybook neumí přenést. */
function Detail({ costs, papers, ...props }: Props) {
  return <JobDetailView {...props} costs={<CostsList companyId="company-1" costs={costs} />} papers={<PapersList companyId="company-1" now={props.now} records={papers} />} />;
}

const meta = {
  title: 'Obrazovky/Šuplík · detail zakázky',
  component: Detail,
  parameters: { layout: 'fullscreen' },
  args: { now: new Date(2026, 10, 10), back: { label: 'Zpět na zakázky', title: 'Zakázky', onPress: noop }, onOpenRoom: noop, state: { ...settled, data: floor }, memories: memoryRecords([]), costs: memoryRecords([]), documents: { companyId: 'company-1', quotes: memoryRecords([]), invoices: memoryRecords([]) }, papers: memoryRecords([]), onOpenDocument: noop, onOpenProtocol: noop },
} satisfies Meta<typeof Detail>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: JobState): Story => ({ name, args: { state } });

export const Open: Story = { name: 'Rozdělaná s návštěvami' };
export const WithPapers: Story = { name: 'S dokumenty', args: { papers: memoryRecords([paperRow('1', 'Záruční list', '2026-11-05T10:00:00+01:00')]) } };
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
export const ProtocolToSign = storyOf('Protokol k podpisu', { ...settled, data: { ...floor, handover_protocol: { id: 'protocol-1', signed: false } } });
export const ProtocolSigned = storyOf('Podepsaný protokol', { ...settled, data: { ...floor, status: 'completed', handover_protocol: { id: 'protocol-1', signed: true } } });
export const NoRoom = storyOf('Zákazník ještě nenapsal', { ...settled, data: { ...floor, status: 'enquiry', visits_count: 0, visits: [], room_id: null } });
export const Lost = storyOf('Ztracená', { ...settled, data: { ...floor, status: 'lost', visits_count: 0, visits: [] } });
export const LastYear = storyOf('Loňská', { ...settled, data: { ...floor, status: 'completed', created_at: '2025-10-29T15:05:00+01:00', visits_count: 1, visits: [visit(1, '2025-12-30T08:00:00+01:00', '2026-01-02T15:00:00+01:00')] } });
export const Loading = storyOf('Načítá', { ...settled, data: null, loading: true });
export const Failed = storyOf('Chyba čtení', { ...settled, data: null, failure: networkFailure.message });

const owned = (work_balance: Job['work_balance'], costs = memoryRecords(spent)): Story => ({ args: { state: { ...settled, data: { ...floor, work_balance } }, costs } });

export const Balance: Story = { name: 'Zbývá na práci a náklady', ...owned(balanceOf()) };
export const BalanceNoCosts: Story = { name: 'Zbývá na práci, zatím bez nákladů (návrh ke schválení)', ...owned(balanceOf({ costs_hellers: 0, remaining_hellers: 8_500_000 }), memoryRecords([])) };
export const BalanceNothingInvoiced: Story = { name: 'Zbývá na práci, nic nevyfakturováno', ...owned(balanceOf({ nothing_invoiced: true, invoiced_hellers: 0, remaining_hellers: -2_345_000 })) };
export const BalanceNegative: Story = { name: 'Zbývá na práci, záporné', ...owned(balanceOf({ remaining_hellers: -345_000, invoiced_hellers: 2_000_000 })) };
export const BalanceIncomplete: Story = {
  name: 'Zbývá na práci, neúplné a v jiné měně',
  ...owned(
    balanceOf({
      basis: 'without_vat',
      complete: false,
      gaps: [
        { kind: 'unclear_costs', count: 2 },
        { kind: 'costs_without_vat_base', count: 1 },
      ],
      other_currencies: [{ currency: 'EUR', costs_hellers: 12_000, count: 1 }],
    }),
  ),
};
export const BalanceCostsMore: Story = { name: 'Náklady na víc stránek', ...owned(balanceOf(), memoryRecords(spent, { hasMore: true })) };
export const BalanceCostsFailed: Story = { name: 'Náklady se nenačetly', ...owned(balanceOf(), memoryRecords(null, { failure: networkFailure.message })) };

const paying = (name: string, money: Job['money']): Story => storyOf(name, { ...settled, data: { ...floor, money } });

export const Money = paying('Nabídka a zaplaceno', jobMoneyOf({ paid_hellers: 270_050 }));
export const MoneyDeclined = paying('Nabídka odmítnutá, nic zaplaceno', jobMoneyOf({ quote: { address: 'quotes/1', payable_hellers: 1_254_600, state: 'declined' } }));
export const MoneyNoQuote = paying('Zaplaceno bez odeslané nabídky', jobMoneyOf({ quote: null, paid_hellers: 480_000 }));

const documentRow = { initial: null, origin: null, job: null, subtitle: null };
export const DocumentHistory: Story = {
  name: 'Odmítnutá a přijatá nabídka, PDF verze a doplacená faktura',
  args: {
    documents: {
      companyId: 'company-1',
      quotes: memoryRecords([
        {
          ...documentRow, kind: 'quotes', address: 'quotes/2', title: 'Nabídka: Podlaha 2026', status: 'accepted', date: '2026-11-01T10:00:00+01:00',
          document: { summary: 'Horáková, 42 000 Kč', date: null, revision_no: 2, sent_at: '2026-11-02T09:00:00+01:00', accepted_at: '2026-11-03T11:00:00+01:00', pdf_revision_id: 'revision-2' },
        },
        {
          ...documentRow, kind: 'quotes', address: 'quotes/1', title: 'Nabídka: Podlaha 2026', status: 'declined', date: '2026-10-30T10:00:00+01:00',
          document: { summary: 'Horáková, 58 000 Kč', date: null, revision_no: 1, sent_at: '2026-10-30T11:00:00+01:00', declined_at: '2026-10-31T12:00:00+01:00' },
        },
      ]),
      invoices: memoryRecords([{
        ...documentRow, kind: 'invoices', address: 'invoices/1', title: 'Faktura 2026000042', status: 'paid', date: '2026-11-09T16:00:00+01:00',
        document: { summary: 'Horáková, 42 000 Kč', date: null, paid_at: '2026-11-10T10:00:00+01:00' },
      }]),
    },
  },
};
