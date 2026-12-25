import type { Meta, StoryObj } from '@storybook/react-native';
import type { ComponentProps } from 'react';
import { networkFailure } from '@/api/rejection';
import { memoryRecords as records, memoryRow as memory } from '../../../records/memories/memoryFixtures';
import { paperRow } from '../../../records/papers/paperFixtures';
import { PapersList } from '../../../records/papers/Papers';
import { OpenChapterCard, type OpenChapterProps } from './PersonChapters';
import { PersonDetailView } from './PersonDetailScreen';
import type { Person, PersonState } from './usePerson';
import type { WriteToPerson } from './useWriteToPerson';

/**
 * Detail člověka (#288, návrh 11b) nad daty v paměti, bez serveru a navigace: hlavička s avatarem,
 * „Do místnosti“, kapitoly (rozdělaná s kroky, hotové sbalené) a „Co si pamatuju“ s tím, kdo to
 * Báře řekl, a prošlou pamětí. Zavolat, shrnutí
 * hotové kapitoly s penězi a dotaz na Báru z návrhu přijdou se svými tickety (hlášení k #288).
 */
const noop = () => undefined;

const horakova: Person = {
  address: 'people/0192f0c1-7a3e-7000-8000-00000000000b',
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
  identifier: '+420 777 123 456',
  kind: 'individual',
  roles: ['customer'],
  identifiers: [{ type: 'phone', value: '+420 777 123 456' }],
  unverified_contacts: [],
  contact_refused: false,
  billing: null,
  created_at: '2024-03-12T10:00:00+01:00',
  jobs_count: 3,
  jobs: [
    { address: 'jobs/1', title: 'Podlaha 2026', status: 'in_progress', state: 'open', job_site_address: 'Na Ořechovce 14', money: null },
    { address: 'jobs/2', title: 'Koupelna 2024', status: 'completed', state: 'closed', job_site_address: 'Na Ořechovce 14', money: { currency: 'CZK', quote: { address: 'quotes/1', payable_hellers: 2_230_000, state: 'accepted' }, paid_hellers: 2_230_000 } },
    { address: 'jobs/3', title: 'Kuchyň 2023', status: 'lost', state: 'closed', job_site_address: null, money: null },
  ],
  room_id: 'room-1',
};

const visits = [
  { address: 'visits/2', starts_at: '2026-11-08T08:00:00+01:00', ends_at: '2026-11-09T15:00:00+01:00' },
  { address: 'visits/1', starts_at: '2026-10-29T14:00:00+01:00', ends_at: '2026-10-29T15:00:00+01:00' },
];

/** Rozdělaná kapitola s návštěvami z paměti místo detailu zakázky ze serveru. */
const StoryOpenChapter = (props: OpenChapterProps) => <OpenChapterCard {...props} visits={visits} />;

const remembered = [
  memory(4, 'Do pátku je na chalupě.', 'said', '2026-11-03T09:00:00+01:00', { author: { you: false, name: 'Pavel', gender: 'male' }, valid_until: '2026-11-07T18:00:00+01:00' }),
  memory(3, 'Chce šedý vinyl, i do chodby.', 'from_customer', '2026-10-29T15:00:00+01:00'),
  memory(2, 'Platí vždycky hned, převodem.', 'observed', '2025-06-02T10:00:00+02:00'),
  memory(1, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00', { author: { you: true, name: null, gender: null } }),
];

/** Paměť od kolegyně a vlastní paměť řemeslnice: účty mají ženský rod, proto „řekla“ (#992). */
const toldByWomen = [
  memory(2, 'Do pátku je na chalupě.', 'said', '2026-11-03T09:00:00+01:00', { author: { you: false, name: 'Jana', gender: 'female' } }),
  memory(1, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00', { author: { you: true, name: null, gender: 'female' } }),
];

const idle: WriteToPerson = { run: noop, disabled: false, busy: false, failure: null };

const settled = { loading: false, failure: null, retry: noop } satisfies Partial<PersonState>;

type Props = Omit<ComponentProps<typeof PersonDetailView>, 'papers'> & { papers: ReturnType<typeof records> };

/** Dokumenty jsou v `args` jako data a prvek Reactu vzniká až tady: prvky v `args` Storybook neumí přenést. */
function Detail({ papers, ...props }: Props) {
  return <PersonDetailView {...props} papers={<PapersList companyId={props.companyId} now={props.now} records={papers} />} />;
}

const meta = {
  title: 'Obrazovky/Šuplík · detail člověka',
  component: Detail,
  parameters: { layout: 'fullscreen' },
  args: {
    companyId: 'storybook',
    now: new Date(2026, 10, 10),
    back: { label: 'Zpět na lidi', title: 'Lidé', onPress: noop },
    onOpenRoom: noop,
    write: idle,
    OpenChapter: StoryOpenChapter,
    state: { ...settled, data: horakova },
    memories: records(remembered),
    papers: records([]),
  },
} satisfies Meta<typeof Detail>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Customer: Story = { name: 'Zákaznice s kapitolami a pamětí' };
export const WithPapers: Story = { name: 'S dokumenty', args: { papers: records([paperRow('1', 'Smlouva o dílo', '2026-11-05T10:00:00+01:00')]) } };
export const ManyJobs: Story = { name: 'Víc zakázek, než server poslal', args: { state: { ...settled, data: { ...horakova, jobs_count: 12 } } } };
export const MoreMemories: Story = { name: 'Paměť na víc stránek', args: { memories: records(remembered, { hasMore: true }) } };
export const ToldByWomen: Story = { name: 'Paměť od kolegyně a řemeslnice', args: { memories: records(toldByWomen) } };
export const NoRoom: Story = { name: 'Ještě nenapsal: „Napsat“', args: { state: { ...settled, data: { ...horakova, room_id: null } } } };
export const Writing: Story = { name: '„Napsat“ běží', args: { state: { ...settled, data: { ...horakova, room_id: null } }, write: { ...idle, disabled: true, busy: true } } };
export const CannotWrite: Story = {
  name: '„Napsat“ bez kontaktu: věta ze serveru',
  args: {
    state: { ...settled, data: { ...horakova, room_id: null, identifier: null, identifiers: [] } },
    write: { ...idle, failure: 'Tomuhle člověku není kudy napsat, nemá zapsaný kontakt. Doplň mu telefon nebo e-mail.' },
  },
};
const twoNumbers = [
  { type: 'phone', value: '+420 777 123 456' },
  { type: 'phone', value: '+420 602 000 111' },
  { type: 'email', value: 'jana@example.cz' },
];
export const Contacts: Story = { name: 'Dvě čísla a e-mail', args: { state: { ...settled, data: { ...horakova, identifiers: twoNumbers } } } };
export const UnverifiedOnly: Story = {
  name: 'Jen neověřený kontakt',
  args: { state: { ...settled, data: { ...horakova, identifiers: [], unverified_contacts: [{ type: 'phone', value: '+420 777 123 456' }] } } },
};
export const Refused: Story = { name: 'Se zákazem: nechce zprávy od Báry', args: { state: { ...settled, data: { ...horakova, contact_refused: true } } } };
export const Billing: Story = {
  name: 'S fakturačními údaji',
  args: {
    state: {
      ...settled,
      data: { ...horakova, billing: { name: 'Horáková Interiéry s.r.o.', ico: '27074358', dic: 'CZ27074358', address: { street: 'Dlouhá', building_number: '12', city: 'Praha', postal_code: '110 00', country: null } } },
    },
  },
};
export const Nameless: Story = {
  name: 'Bez jména, bez zakázek a bez paměti',
  args: { state: { ...settled, data: { ...horakova, name: null, short_name: null, initial: null, name_forms: null, jobs_count: 0, jobs: [], created_at: '2026-11-01T10:00:00+01:00' } }, memories: records([]) },
};
export const Loading: Story = { name: 'Načítá', args: { state: { ...settled, data: null, loading: true }, memories: records(null, { loading: true }) } };
export const Failed: Story = { name: 'Chyba čtení', args: { state: { ...settled, data: null, failure: networkFailure.message } } };
