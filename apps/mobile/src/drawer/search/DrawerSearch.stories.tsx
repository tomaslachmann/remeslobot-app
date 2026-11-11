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
 * jde psát; odeslání tu nic nespustí. Řádek zakázky je tlačítko a nese slovo stavu, detail ale
 * otevírá až navigace; člověk, doklad a záznam druhu, který aplikace nezná, se jen čtou (#288, #292).
 * Křížek v liště hledání zruší; zrušené hledání má jen otázku a lištu v klidu, nepovedené zrušení řekne lišta.
 */
const noop = () => undefined;

const record = (address: string, title: string, subtitle: string | null, status: string | null = null): RecordRow => ({ address, kind: address.split('/')[0] ?? '', title, subtitle, date: null, status, initial: null, origin: null, job: null });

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

  return <DrawerSearchView state={state} question={question} cancel={cancel} onBack={noop} onOpenRecord={noop} />;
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
        records: [record('jobs/3', 'Terasa', 'Novák, Řevnice', 'in_progress'), record('people/7', 'Pavel Novák', 'Petřiny'), record('documents/41', '2026-041', '8. 10. 2026'), record('warehouse/2', 'Prkna modřín', '14 m²')],
      },
    }),
  },
};
export const NothingFound: Story = { name: 'Nic takového není', args: { state: shown({ ...asked, state: 'done', answer: { sentence: 'V šuplíku nic takového není.', records: [] } }) } };
export const NotFoundOut: Story = { name: 'Nedohledala to', args: { state: shown({ ...asked, state: 'failed', answer: { sentence: 'Teď jsem to nedohledala, zkus to říct jinak.', records: [] } }) } };
export const QuestionNotSent: Story = { name: 'Další otázku se nepovedlo poslat', args: { failure: networkFailure.message } };
export const Loading: Story = { name: 'Načítání', args: { state: { search: null, loading: true, failure: null, retry: noop } } };
export const Failed: Story = { name: 'Chyba', args: { state: { search: null, loading: false, failure: networkFailure.message, retry: noop } } };
