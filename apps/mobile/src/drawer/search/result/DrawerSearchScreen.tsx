import { useRouter } from 'expo-router';
import { StyleSheet, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { SearchingBar } from '@/ui/bar/searching/SearchingBar';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { Orb } from '@/ui/identity/orb/Orb';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { DrawerPage } from '../../page/DrawerPage';
import type { RecordRow } from '../../records/recordSource';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import { drawerSection } from '../../sections/drawerSections';
import { useDrawer } from '../../source/useDrawer';
import { ReadStatus } from '../../status/DrawerStatus';
import { wholeDrawerHref } from '../../whole/wholeDrawerHref';
import { useDrawerQuestion, type DrawerQuestion } from '../ask/useDrawerQuestion';
import { DrawerSearchBar } from '../DrawerSearchBar';
import { drawerSearchHref } from './drawerSearchHref';
import { SearchRecords } from './records/SearchRecords';
import { useCancelDrawerSearch, type DrawerSearchCancel } from './useCancelDrawerSearch';
import { useDrawerSearch, type DrawerSearch, type DrawerSearchState } from './useDrawerSearch';

const texts = drawerTexts.search;

/** Přihrádka, ze které otázka přišla; `null` u otázky z celého šuplíku a u jména, které aplikace nezná. */
const sectionOf = (search: DrawerSearch | null) => (search === null || search.section === null ? null : drawerSection(search.section));

/**
 * Výsledek hledání v šuplíku (#849, návrh 12 a 11i): otázka řemeslníka, věta Báry a pod ní záznamy,
 * ze kterých ji má (zakladatel 4. 11. 2026: „platí kolo 12“). Odpověď zůstává tady, do rozhovoru
 * nejde. „Šuplík“ vede do celého šuplíku stejně jako z přihrádky a odejít jde jen jednou. Další
 * otázka z lišty tenhle výsledek nahradí svým a ptá se z téže přihrádky. Ťuknutí na záznam otevře
 * jeho detail podle druhu (#934). Dnešek firmy pro kartu zakázky bere ze vstupu do šuplíku jako
 * přihrádka Zakázky.
 */
export function DrawerSearchScreen({ companyId, searchId }: { companyId: string; searchId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = useDrawerSearch(companyId, searchId);
  const question = useDrawerQuestion(companyId, sectionOf(state.search), (next) => router.replace(drawerSearchHref(companyId, next.id)));

  const cancel = useCancelDrawerSearch(companyId, searchId);
  const openRecord = useOpenRecord(companyId, once, 'search');
  const { drawer } = useDrawer(companyId);

  return (
    <DrawerSearchView
      state={state}
      today={drawer?.today ?? null}
      question={question}
      cancel={cancel}
      onBack={once(() => router.dismissTo(wholeDrawerHref(companyId)))}
      onOpenRecord={openRecord}
    />
  );
}

type ViewProps = {
  state: DrawerSearchState;
  /** Dnešek firmy pro kartu zakázky („zítra 7:30“); `null`, dokud nepřišel. */
  today: string | null;
  /** Otázka Báře z lišty dole (`useDrawerQuestion`). */
  question: DrawerQuestion;
  /** Zrušení běžícího hledání křížkem v liště (`useCancelDrawerSearch`). */
  cancel: DrawerSearchCancel;
  onBack: () => void;
  /** Ťuknutí na záznam, který má detail (`useOpenRecord`). */
  onOpenRecord: (row: RecordRow) => void;
};

/**
 * Podoba výsledku nad daty odkudkoli (obrazovka, Storybook). Dokud Bára hledá, lišta říká, kde:
 * nejdřív větu přihrádky, ze které otázka přišla („Hledám v Dokladech…“), pak to, co o hledání
 * řekne Bára sama. Čtečka čte otázku, větu a pak řádky; odpověď ohlásí, jakmile přijde.
 * Že nic nenašla, řekne Bára svou větou sama („V šuplíku nic takového není.“); aplikace k ní nic
 * nepřidává, ať věta nezazní dvakrát.
 * Hledání jde zrušit křížkem v liště; nepovede-li se to, řekne to lišta a hledání běží dál.
 * Zrušené hledání (`cancelled`) odpověď nemá: zůstane otázka a lišta v klidu, ať se jde zeptat znovu.
 */
export function DrawerSearchView({ state, today, question, cancel, onBack, onOpenRecord }: ViewProps) {
  const { search, loading, failure, retry } = state;
  const answer = search?.answer ?? null;
  useAnnouncement(answer?.sentence);
  const assistant = useAssistant();

  return (
    <DrawerPage {...(search ? { bar: search.state === 'searching' ? <SearchingBarWithCancel status={search.status_text ?? forAssistant(sectionOf(search)?.searching ?? texts.searching, assistant)} cancel={cancel} /> : <DrawerSearchBar question={question} /> } : {})}>
      <View style={styles.back}>
        <HeaderPill kind="back" label={drawerTexts.backToDrawer} title={drawerTexts.title} onPress={onBack} />
      </View>
      <ReadStatus loaded={search !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {search ? <Bubble kind="toAssistant" text={search.question} /> : null}
      {answer === null ? null : <SearchAnswer answer={answer} today={today} onOpenRecord={onOpenRecord} />}
    </DrawerPage>
  );
}

/** Lišta „Bára hledá“ s křížkem; když se zrušit nepovedlo, řekne to nad lištou. */
function SearchingBarWithCancel({ status, cancel: { run, disabled, failure } }: { status: string; cancel: DrawerSearchCancel }) {
  return (
    <View style={styles.bar}>
      {failure === null ? null : <InfoStrip kind="warning" message={failure} />}
      <SearchingBar status={status} onCancel={run} cancelling={disabled} />
    </View>
  );
}

/**
 * Věta Báry s malou koulí a pod ní záznamy v pořadí, v jakém je k větě dala. Koule nezazní zvlášť,
 * kdo mluví, řekne čtečce věta. Když nic nenašla nebo to nedohledala, je tu jen její věta.
 *
 * Záznam kreslí druh z registru (`SearchRecords`): zakázka je stejná karta jako v přihrádce
 * a vede na svůj detail, člověk na svůj detail s avatarem, návštěva na detail dne. Záznam druhu,
 * který detail ještě nemá (doklad TODO(#292)) nebo který aplikace nezná, se ukáže názvem
 * a podtitulem a není tlačítko.
 *
 * TODO(#68): z návrhu 11i tu nejsou nadpisy přihrádek nad skupinami záznamů („Lidé“, „Doklady“)
 * ani věta „Spočítala jsem to jen ze záznamů níže.“; čeká na rozhodnutí zakladatele (otázky z #934).
 */
function SearchAnswer({ answer: { sentence, records }, today, onOpenRecord }: { answer: NonNullable<DrawerSearch['answer']> } & Pick<ViewProps, 'today' | 'onOpenRecord'>) {
  const assistant = useAssistant();

  return (
    <>
      <View style={styles.sentence}>
        <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <Orb size="pill" />
        </View>
        <View style={styles.words}>
          <AssistantSentence assistantName={assistant.name} text={sentence} />
        </View>
      </View>
      {records.length === 0 ? null : <SearchRecords records={records} today={today} onOpen={onOpenRecord} />}
    </>
  );
}

const styles = StyleSheet.create({
  back: { alignItems: 'flex-start' },
  bar: { gap: spacing.s },
  sentence: { flexDirection: 'row', alignItems: 'flex-start', gap: spacing.m },
  words: { flex: 1, minWidth: 0 },
});
