import { useRouter } from 'expo-router';
import { Platform, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { SearchingBar } from '@/ui/bar/searching/SearchingBar';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { Bubble } from '@/ui/conversation/bubble/Bubble';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { HeaderPill } from '@/ui/headers/pill/HeaderPill';
import { Orb } from '@/ui/identity/orb/Orb';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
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
 * otázka z lišty tenhle výsledek nahradí svým a ptá se z téže přihrádky.
 */
export function DrawerSearchScreen({ companyId, searchId }: { companyId: string; searchId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const state = useDrawerSearch(companyId, searchId);
  const question = useDrawerQuestion(companyId, sectionOf(state.search), (next) => router.replace(drawerSearchHref(companyId, next.id)));

  return <DrawerSearchView state={state} question={question} onBack={once(() => router.dismissTo(wholeDrawerHref(companyId)))} />;
}

type ViewProps = {
  state: DrawerSearchState;
  /** Další otázka z lišty; bez ní lišta nic nepřijme. */
  question?: DrawerQuestion;
  onBack: () => void;
};

/**
 * Podoba výsledku nad daty odkudkoli (obrazovka, Storybook). Dokud Bára hledá, lišta říká, kde:
 * nejdřív větu přihrádky, ze které otázka přišla („Hledám v Dokladech…“), pak to, co o hledání
 * řekne Bára sama. Čtečka čte otázku, větu a pak řádky; odpověď ohlásí, jakmile přijde.
 * Zrušené hledání (`cancelled`) odpověď nemá: zůstane otázka a lišta v klidu, ať se jde zeptat znovu.
 * TODO(#924): stav zatím nic nenastavuje, přijde se zrušením hledání.
 */
export function DrawerSearchView({ state, question, onBack }: ViewProps) {
  const { search, loading, failure, retry } = state;
  const answer = search?.answer ?? null;
  const nothingFound = search?.state === 'done' && answer?.records.length === 0;
  useAnnouncement(answer === null ? null : nothingFound ? `${texts.empty}. ${answer.sentence}` : answer.sentence);

  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScreenKeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
          <ScrollView style={styles.fill} contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
            <View style={styles.back}>
              <HeaderPill kind="back" label={drawerTexts.backToDrawer} title={drawerTexts.title} onPress={onBack} />
            </View>
            <ReadStatus loaded={search !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
            {search ? <Bubble kind="toAssistant" text={search.question} /> : null}
            {answer === null ? null : nothingFound ? <EmptyState title={texts.empty} message={answer.sentence} /> : <SearchAnswer answer={answer} />}
          </ScrollView>
          {search ? (
            <View style={styles.bar}>
              {search.state === 'searching' ? <SearchingBar status={search.status_text ?? sectionOf(search)?.searching ?? texts.searching} /> : <DrawerSearchBar question={question} />}
            </View>
          ) : null}
        </ScreenKeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

/**
 * Věta Báry s malou koulí a pod ní záznamy v pořadí, v jakém je k větě dala. Koule nezazní zvlášť,
 * kdo mluví, řekne čtečce věta. Když to Bára nedohledala, je tu jen její věta.
 *
 * TODO(#934): ťuknutí na řádek otevře detail podle druhu záznamu a řádek ponese i to, co má vpravo
 * (slovo stavu); do té doby řádek není tlačítko a ukazuje název s podtitulem.
 */
function SearchAnswer({ answer: { sentence, records } }: { answer: NonNullable<DrawerSearch['answer']> }) {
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
          {records.map(({ address, title, subtitle }) => (
            <ListRow key={address} title={title} {...(subtitle === null ? {} : { subtitle })} />
          ))}
        </RowGroup>
      )}
    </>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  content: { paddingTop: spacing.xxs, paddingHorizontal: spacing.l, paddingBottom: spacing.l, gap: spacing.m },
  back: { alignItems: 'flex-start' },
  sentence: { flexDirection: 'row', alignItems: 'flex-start', gap: spacing.m },
  words: { flex: 1, minWidth: 0 },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
