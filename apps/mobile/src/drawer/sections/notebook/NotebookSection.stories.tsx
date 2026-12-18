import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { idleQuestion } from '../../search/ask/idleQuestion';
import { DrawerSectionView } from '../../section/DrawerSectionScreen';
import type { DrawerRead } from '../../source/useDrawerRead';
import type { DrawerSectionModule } from '../drawerSection';
import { allDone, emptyNotebook, notebook } from './notebookFixtures';
import { NotebookView, type DrawerNotebook } from './NotebookContent';
import { notebookSection } from './notebookSection';
import type { EntryStateChange } from './useNotebookEntryState';

/**
 * Přihrádka Zápisník (#1585) v kostře přihrádky nad daty v paměti, bez serveru a navigace: dva seznamy podle jmen
 * s otevřenými a hotovými věcmi, věc z nabídky zakázky, seznam jen s hotovými, odmítnutá změna větou serveru, běžící
 * změna, prázdný stav, načítání a chyba čtení.
 */
const noop = () => undefined;
const idle: EntryStateChange = { change: noop, running: null, failure: null };

const read = (data: DrawerNotebook | null, extra: Partial<DrawerRead<DrawerNotebook>> = {}): DrawerRead<DrawerNotebook> => ({ data, loading: false, failure: null, retry: noop, ...extra });

const sectionOf = (state: DrawerRead<DrawerNotebook>, entryState: EntryStateChange = idle): DrawerSectionModule => ({
  ...notebookSection,
  Content: function StoryContent() {
    return <NotebookView read={state} entryState={entryState} />;
  },
});

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka Zápisník',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop, section: sectionOf(read(notebook)) },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: DrawerRead<DrawerNotebook>, entryState?: EntryStateChange): Story => ({ name, args: { section: sectionOf(state, entryState) } });

export const Lists: Story = { name: 'Seznamy s otevřenými a hotovými věcmi' };
export const AllDone = storyOf('Seznam jen s hotovými', read(allDone));
export const Running = storyOf('Změna věci běží', read(notebook), { ...idle, running: notebook.lists[0]?.entries[0]?.entry ?? null });
export const Cancelled = storyOf('Zrušená věc', read(notebook), { ...idle, failure: 'Tahle věc je zrušená, odškrtnout ani vrátit ji tady nejde.' });
export const Offline = storyOf('Bez signálu', read(notebook), { ...idle, failure: networkFailure.message });
export const Empty = storyOf('Prázdný zápisník', read(emptyNotebook));
export const Loading = storyOf('Načítá', read(null, { loading: true }));
export const Failed = storyOf('Chyba čtení', read(null, { failure: networkFailure.message }));
