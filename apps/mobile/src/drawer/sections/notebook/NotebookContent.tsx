import type { components } from '@remeslobot/contracts';
import { StyleSheet, View } from 'react-native';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { useDrawerRead, type DrawerRead } from '../../source/useDrawerRead';
import { ReadStatus } from '../../status/DrawerStatus';
import type { DrawerSectionContentProps } from '../drawerSection';
import { NotebookList } from './NotebookList';
import { notebookTexts } from './notebookTexts';
import { useNotebookEntryState, type EntryStateChange } from './useNotebookEntryState';

/** Přihrádka Zápisník z `GET …/drawer/notebook` (#1584): seznamy podle jmen, v nich otevřené věci a hotové. */
export type DrawerNotebook = components['schemas']['DrawerNotebookResource'];
export type NotebookListData = DrawerNotebook['lists'][number];
export type NotebookEntry = NotebookListData['entries'][number];
/** Cílový stav věci při ťuknutí, jak ho zná kontrakt. */
export type NotebookState = components['schemas']['ChangeNotebookEntryStateRequest']['state'];

/** Zápisník firmy `companyId` v cache šuplíku jako ostatní čtení; co zneplatní šuplík, zneplatní i ho. */
function useNotebook(companyId: string): DrawerRead<DrawerNotebook> {
  const { api } = useServices();

  return useDrawerRead(companyId, ['notebook'], () => answer(api.GET('/companies/{company}/drawer/notebook', { params: { path: { company: companyId } } })));
}

/**
 * Obsah přihrádky Zápisník (#1585): seznamy tak, jak je vrací server (jména jsou z dat, žádné pevné druhy), v nich
 * otevřené věci od nejstarší a pod nimi hotové. Ťuknutí na věc ji odškrtne nebo vrátí; aplikace nic nepřeskládává,
 * po změně se čte znovu. Nová věc se přidává větou Báře, formulář tu není.
 */
export function NotebookContent({ companyId }: DrawerSectionContentProps) {
  return <NotebookView read={useNotebook(companyId)} entryState={useNotebookEntryState(companyId)} />;
}

type ViewProps = {
  readonly read: DrawerRead<DrawerNotebook>;
  readonly entryState: EntryStateChange;
};

/** Zápisník nad daty odkudkoli (přihrádka, Storybook): stav čtení, věta o neúspěšné změně a pod ní seznamy, když jsou. */
export function NotebookView({ read: { data, loading, failure, retry }, entryState }: ViewProps) {
  return (
    <View style={styles.content}>
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={notebookTexts.loading} />
      {entryState.failure === null ? null : <InfoStrip kind="warning" message={entryState.failure} />}
      {data === null ? null : data.lists.every(({ entries }) => entries.length === 0) ? (
        <EmptyState {...drawerTexts.sections.notebook.empty} />
      ) : (
        data.lists.map((list) => <NotebookList key={list.name} list={list} running={entryState.running} onChange={entryState.change} />)
      )}
    </View>
  );
}

const styles = StyleSheet.create({ content: { gap: spacing.xl } });
