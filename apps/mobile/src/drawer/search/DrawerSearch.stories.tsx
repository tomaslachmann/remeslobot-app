import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { networkFailure } from '@/api/rejection';
import type { RecordRow } from '../records/recordSource';
import type { DrawerQuestion } from './ask/useDrawerQuestion';
import { DrawerSearchView } from './result/DrawerSearchScreen';
import type { DrawerSearchCancel } from './result/useCancelDrawerSearch';
import type { DrawerSearch, DrawerSearchState } from './result/useDrawerSearch';

/**
 * Výsledek hledání v šuplíku (#849, návrh 12 a 11i) nad daty v paměti, bez serveru a navigace:
 * Bára hledá, odpověděla větou se záznamy, nic nenašla, nedohledala to, načítání a chyba. Do lišty
 * jde psát; odeslání tu nic nespustí. Zakázka je stejná karta jako v přihrádce Zakázky (#986):
 * věta stavu, průběh i ztlumení z doby odpovědi; karta je tlačítko, detail ale otevírá až navigace.
 * Doklad a záznam druhu, který aplikace nezná, se jen čtou (#288, #292).
 * Křížek v liště hledání zruší; zrušené hledání má jen otázku a lištu v klidu, nepovedené zrušení řekne lišta.
 */
const noop = () => undefined;

/** Dnešek firmy v příbězích: úterý 10. 11. 2026. */
const TODAY = '2026-11-10';

const record = (address: string, title: string, subtitle: string | null, status: string | null = null, job: RecordRow['job'] = null): RecordRow => ({ address, kind: address.split('/')[0] ?? '', title, subtitle, date: null, status, initial: null, origin: null, job });

type Glance = NonNullable<RecordRow['job']>;

/** Zakázka Nováka, jak ji Bára četla při odpovědi; `rest` mění větu stavu, průběh a ztlumení. */
const novakJob = (rest: Partial<Glance> = {}): Glance => ({
  customer: { address: 'people/7', name: 'Pavel Novák', short_name: 'Novák', initial: 'N', name_forms: { genitive: 'Nováka', dative: 'Novákovi', accusative: 'Nováka', instrumental: 'Novákem' } },
  sentence: null,
  progress: null,
  quoted_at: null,
  muted: false,
  money: null,
  ...rest,
});
const terrace = record('jobs/3', 'Terasa', 'Novák, Řevnice', 'in_progress', novakJob({ progress: { day: 2, days: 3, next_at: '2026-11-11T07:30:00+01:00' } }));

const asked: DrawerSearch = { id: 'storybook', question: 'Novák faktury', section: 'documents', state: 'searching', status_text: null, answer: null };
const answered: DrawerSearch = {
  ...asked,
  state: 'done',
  answer: {
    sentence: 'Pavel Novák má tři faktury, jedna je po splatnosti.',
    records: [record('people/7', 'Pavel Novák', 'Petřiny'), record('documents/41', '2026-041', '8. 10. 2026'), record('documents/12', '2025-102', '17. 11. 2025'), record('documents/5', '2025-047', '2. 5. 2025')],
  },
};

const shown = (search: DrawerSearch): DrawerSearchState => ({ search, loading: false, failure: null, retry: noop });

/** Výsledek s lištou, do které jde psát. */
function Result({ state, failure = null, cancelFailure = null }: { state: DrawerSearchState; failure?: string | null; cancelFailure?: string | null }) {
  const [text, setText] = useState('');
  const question: DrawerQuestion = { text, changeText: setText, send: noop, searching: null, failure, disabled: false };

  const cancel: DrawerSearchCancel = { run: noop, disabled: false, failure: cancelFailure };

  return <DrawerSearchView state={state} today={TODAY} question={question} cancel={cancel} onBack={noop} onOpenRecord={noop} />;
}

const meta = {
  title: 'Obrazovky/Šuplík · hledání',
  component: Result,
  parameters: { layout: 'fullscreen' },
  args: { state: shown(answered) },
} satisfies Meta<typeof Result>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Searching: Story = { name: 'Bára hledá v přihrádce', args: { state: shown(asked) } };
export const SearchingFurther: Story = { name: 'Bára říká, kde hledá', args: { state: shown({ ...asked, status_text: 'Dívám se na faktury pana Nováka z loňska a letoška.' }) } };
export const Cancelled: Story = { name: 'Hledání zrušené křížkem', args: { state: shown({ ...asked, state: 'cancelled' }) } };
export const CancelFailed: Story = { name: 'Hledání se nepovedlo zrušit', args: { state: shown(asked), cancelFailure: networkFailure.message } };
export const Answered: Story = { name: 'Věta a záznamy' };
export const AcrossKinds: Story = {
  name: 'Záznamy různých druhů',
  args: {
    state: shown({
      ...asked,
      question: 'co je s Novákem',
      section: null,
      state: 'done',
      answer: {
        sentence: 'U Nováka děláš terasu, je rozdělaná. Poslední faktura je po splatnosti.',
        records: [terrace, record('people/7', 'Pavel Novák', 'Petřiny'), record('documents/41', '2026-041', '8. 10. 2026'), record('warehouse/2', 'Prkna modřín', '14 m²')],
      },
    }),
  },
};
export const Jobs: Story = {
  name: 'Zakázky jako karty',
  args: {
    state: shown({
      ...asked,
      question: 'co mám u Nováka rozdělané',
      section: 'jobs',
      state: 'done',
      answer: {
        sentence: 'U Nováka máš šest zakázek. Terasu děláš, podlaha v chodbě čeká na tebe a na plot ti pořád neodpověděl.',
        records: [
          terrace,
          record('jobs/4', 'Podlaha v chodbě', 'Novák', 'agreed', novakJob({ sentence: 'waiting_on_you', progress: { day: 0, days: 3, next_at: '2026-11-12T08:00:00+01:00' } })),
          record('jobs/5', 'Plot', 'Novák', 'quoted', novakJob({ sentence: 'waiting_on_customer', quoted_at: '2026-10-22T09:00:00+02:00', muted: true })),
          record('jobs/6', 'Kuchyň', 'Novák, Petřiny', 'enquiry', novakJob({ sentence: 'proposed' })),
          record('jobs/7', 'Koupelna', 'Novák', 'completed', novakJob()),
          record('jobs/8', 'Schody', 'Novák', 'quoted', null),
        ],
      },
    }),
  },
};
export const NothingFound: Story = { name: 'Nic takového není', args: { state: shown({ ...asked, state: 'done', answer: { sentence: 'V šuplíku nic takového není.', records: [] } }) } };
export const NotFoundOut: Story = { name: 'Nedohledala to', args: { state: shown({ ...asked, state: 'failed', answer: { sentence: 'Teď jsem to nedohledala, zkus to říct jinak.', records: [] } }) } };
export const QuestionNotSent: Story = { name: 'Další otázku se nepovedlo poslat', args: { failure: networkFailure.message } };
export const Loading: Story = { name: 'Načítání', args: { state: { search: null, loading: true, failure: null, retry: noop } } };
export const Failed: Story = { name: 'Chyba', args: { state: { search: null, loading: false, failure: networkFailure.message, retry: noop } } };
