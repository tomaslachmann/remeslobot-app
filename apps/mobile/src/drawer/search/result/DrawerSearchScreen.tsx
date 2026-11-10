import { useRouter } from 'expo-router';
import { StyleSheet, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { SearchingBar } from '@/ui/bar/searching/SearchingBar';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { Orb } from '@/ui/identity/orb/Orb';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { DrawerPage } from '../../page/DrawerPage';
import type { RecordRow } from '../../records/recordSource';
import { RecordListRow } from '../../records/row/RecordListRow';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import { drawerSection } from '../../sections/drawerSections';
import { ReadStatus } from '../../status/DrawerStatus';
import { wholeDrawerHref } from '../../whole/wholeDrawerHref';
import { useDrawerQuestion, type DrawerQuestion } from '../ask/useDrawerQuestion';
import { DrawerSearchBar } from '../DrawerSearchBar';
import { drawerSearchHref } from './drawerSearchHref';
import { useDrawerSearch, type DrawerSearch, type DrawerSearchState } from './useDrawerSearch';

const texts = drawerTexts.search;

/** Přihrádka, ze které otázka přišla; `null` u otázky z celého šuplíku a u jména, které aplikace nezná. */
const sectionOf = (search: DrawerSearch | null) => (search === null || search.section === null ? null : drawerSection(search.section));

/**
 * Výsledek hledání v šuplíku (#849, návrh 12 a 11i): otázka řemeslníka, věta Báry a pod ní záznamy,
 * ze kterých ji má (zakladatel 4. 11. 2026: „platí kolo 12“). Odpověď zůstává tady, do rozhovoru
 * nejde. „Šuplík“ vede do celého šuplíku stejně jako z přihrádky a odejít jde jen jednou. Další
 * otázka z lišty tenhle výsledek nahradí svým a ptá se z téže přihrádky. Ťuknutí na záznam otevře
 * jeho detail podle druhu (#934).
 */
export function DrawerSearchScreen({ companyId, searchId }: { companyId: string; searchId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = useDrawerSearch(companyId, searchId);
  const question = useDrawerQuestion(companyId, sectionOf(state.search), (next) => router.replace(drawerSearchHref(companyId, next.id)));

  const openRecord = useOpenRecord(companyId, once, 'search');

  return <DrawerSearchView state={state} question={question} onBack={once(() => router.dismissTo(wholeDrawerHref(companyId)))} onOpenRecord={openRecord} />;
}

type ViewProps = {
  state: DrawerSearchState;
  /** Otázka Báře z lišty dole (`useDrawerQuestion`). */
  question: DrawerQuestion;
  onBack: () => void;
  /** Ťuknutí na záznam, který má detail; bez něj se řádky jen čtou. */
  onOpenRecord?: (row: RecordRow) => void;
};

/**
 * Podoba výsledku nad daty odkudkoli (obrazovka, Storybook). Dokud Bára hledá, lišta říká, kde:
 * nejdřív větu přihrádky, ze které otázka přišla („Hledám v Dokladech…“), pak to, co o hledání
 * řekne Bára sama. Čtečka čte otázku, větu a pak řádky; odpověď ohlásí, jakmile přijde.
 * Že nic nenašla, řekne Bára svou větou sama („V šuplíku nic takového není.“); aplikace k ní nic
 * nepřidává, ať věta nezazní dvakrát.
 * Zrušené hledání (`cancelled`) odpověď nemá: zůstane otázka a lišta v klidu, ať se jde zeptat znovu.
 * TODO(#924): stav zatím nic nenastavuje, přijde se zrušením hledání.
 */
export function DrawerSearchView({ state, question, onBack, onOpenRecord }: ViewProps) {
  const { search, loading, failure, retry } = state;
  const answer = search?.answer ?? null;
  useAnnouncement(answer?.sentence);

  return (
    <DrawerPage {...(search ? { bar: search.state === 'searching' ? <SearchingBar status={search.status_text ?? sectionOf(search)?.searching ?? texts.searching} /> : <DrawerSearchBar question={question} /> } : {})}>
      <View style={styles.back}>
        <HeaderPill kind="back" label={drawerTexts.backToDrawer} title={drawerTexts.title} onPress={onBack} />
      </View>
      <ReadStatus loaded={search !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {search ? <Bubble kind="toAssistant" text={search.question} /> : null}
      {answer === null ? null : <SearchAnswer answer={answer} onOpenRecord={onOpenRecord} />}
    </DrawerPage>
  );
}

/**
 * Věta Báry s malou koulí a pod ní záznamy v pořadí, v jakém je k větě dala. Koule nezazní zvlášť,
 * kdo mluví, řekne čtečce věta. Když nic nenašla nebo to nedohledala, je tu jen její věta.
 *
 * Řádek kreslí druh záznamu z registru: zakázka vede na svůj detail a nese slovo stavu, člověk
 * na svůj detail s avatarem. Záznam druhu, který detail ještě nemá (termín TODO(#290), doklad TODO(#292)) nebo
 * který aplikace nezná, se ukáže názvem a podtitulem a není tlačítko.
 *
 * TODO(#68): z návrhu 11i tu nejsou nadpisy přihrádek nad skupinami záznamů („Lidé“, „Doklady“)
 * ani věta „Spočítala jsem to jen ze záznamů níže.“; čeká na rozhodnutí zakladatele (otázky z #934).
 */
function SearchAnswer({ answer: { sentence, records }, onOpenRecord }: { answer: NonNullable<DrawerSearch['answer']>; onOpenRecord: ViewProps['onOpenRecord'] }) {
  return (
    <>
      <View style={styles.sentence}>
        <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <Orb size="pill" />
        </View>
        <View style={styles.words}>
          <AssistantSentence assistantName={texts.assistantName} text={sentence} />
        </View>
      </View>
      {records.length === 0 ? null : (
        <RowGroup>
          {records.map((row) => (
            <RecordListRow key={row.address} row={row} {...(onOpenRecord === undefined ? {} : { onOpen: onOpenRecord })} />
          ))}
        </RowGroup>
      )}
    </>
  );
}

const styles = StyleSheet.create({
  back: { alignItems: 'flex-start' },
  sentence: { flexDirection: 'row', alignItems: 'flex-start', gap: spacing.m },
  words: { flex: 1, minWidth: 0 },
});
