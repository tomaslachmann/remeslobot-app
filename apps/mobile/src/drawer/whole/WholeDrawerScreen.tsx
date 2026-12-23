import { useRouter } from 'expo-router';
import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { accountTexts } from '@/account/accountTexts';
import { roomTexts } from '@/room/roomTexts';
import { Button } from '@/ui/controls/button/Button';
import { DrawerTile } from '@/ui/drawer/drawerTile/DrawerTile';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { ExportAll } from '../export/ExportAll';
import { DrawerPage } from '../page/DrawerPage';
import { useDrawerQuestion, type DrawerQuestion } from '../search/ask/useDrawerQuestion';
import { DrawerSearchBar } from '../search/DrawerSearchBar';
import { drawerSearchHref } from '../search/result/drawerSearchHref';
import { drawerSection } from '../sections/drawerSections';
import { useDrawer, type DrawerState } from '../source/useDrawer';
import { DrawerStatus } from '../status/DrawerStatus';
import { useLargeText } from '@/ui/accessibility/useLargeText';

const COLUMNS = 3;

/**
 * Celý šuplík (#878, návrh 10b): devět pevných přihrádek jako dlaždice. Ťuknutí na dlaždici otevře
 * přihrádku (#879) a „Zpět k Báře“ vrací do rozhovoru. Otázka z lišty jde Báře bez přihrádky, hledá
 * tedy v celém šuplíku, a její výsledek se otevře nad šuplíkem (#934). Odejít jde jen jednou: druhé
 * ťuknutí už druhou přihrádku neotevře ani druhé `back` nepošle, a výsledek hledání se neotevře
 * tomu, kdo mezitím odešel jinam.
 */
export function WholeDrawerScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const state = useDrawer(companyId);
  const once = useLeaveOnce();

  const openSection = (name: string) =>
    once(() => router.navigate({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: name } }))();

  const question = useDrawerQuestion(companyId, null, (search) => once(() => router.push(drawerSearchHref(companyId, search.id)))());
  const openAccount = once(() => router.navigate({ pathname: '/(app)/companies/[company]/account', params: { company: companyId } }));

  return <WholeDrawerView state={state} question={question} onBack={once(() => router.back())} onOpenSection={openSection} onOpenAccount={openAccount} exportAll={<ExportAll companyId={companyId} />} />;
}

type ViewProps = {
  state: DrawerState;
  /** Otázka Báře z lišty dole (`useDrawerQuestion`). */
  question: DrawerQuestion;
  onBack: () => void;
  /** Bez něj dlaždice není tlačítko, jen se čte. */
  onOpenSection?: (name: string) => void;
  /** Odkaz „Účet a předplatné“ pod dlaždicemi (návrh 10b, #315); bez něj tam odkaz není. */
  onOpenAccount?: () => void;
  /** „Odnes si všechno“ pod dlaždicemi (návrh 10b, #1623); čte si vlastní data, proto ji dává obrazovka. */
  exportAll?: ReactNode;
};

/**
 * Podoba celého šuplíku nad daty odkudkoli (obrazovka, Storybook). Dlaždice jsou v pořadí, v jakém
 * přihrádky poslal server; aplikace je neřadí, takže se po změně dat nepřeskládají. Jméno, které
 * aplikace nezná (novější server), dlaždici nemá: neznámá přihrádka se neukazuje (rozhodnutí
 * zakladatele 10. 11. 2026). Údaj na dlaždici skládá modul z počtu ze serveru; přihrádka, která
 * ho nemá, ukáže jen název. Dlaždice drží šířku třetiny řádku při jakémkoli počtu: neúplný
 * poslední řádek doplní prázdná místa.
 *
 * Pod dlaždicemi je odkaz „Účet a předplatné“ (návrh 10b), i když se šuplík nenačetl: na účet
 * a odhlášení se jde dostat vždycky.
 */
export function WholeDrawerView({ state, question, onBack, onOpenSection, onOpenAccount, exportAll }: ViewProps) {
  const { drawer } = state;
  const assistant = useAssistant();
  const known = (drawer?.sections ?? []).flatMap(({ name, count, figures = {} }) => {
    const section = drawerSection(name);

    return section ? [{ ...section, count: count === undefined ? undefined : section.tileCount?.(count, figures), attention: count !== undefined && (section.tileAttention?.(count, figures) ?? false) }] : [];
  });
  // Při velkém písmu jedna dlaždice na řádek, ať se názvy nelámou uprostřed slova.
  const stacked = useLargeText();
  const spare = stacked ? 0 : (COLUMNS - (known.length % COLUMNS)) % COLUMNS;

  return (
    <DrawerPage bar={<DrawerSearchBar question={question} />}>
      <PageHeader title={drawerTexts.title} lead={drawerTexts.lead} back={{ label: roomTexts.back(assistant), onPress: onBack }} />
      <DrawerStatus state={state} />
      {drawer ? (
        <View style={styles.grid}>
          {known.map(({ name, icon, title, count, attention }) => (
            <View key={name} style={stacked ? styles.row : styles.cell}>
              <DrawerTile icon={icon} title={forAssistant(title, assistant)} {...(count === undefined ? {} : { count })} attention={attention} onPress={onOpenSection && (() => onOpenSection(name))} />
            </View>
          ))}
          {Array.from({ length: spare }, (_, index) => (
            <View key={index} style={styles.cell} />
          ))}
        </View>
      ) : null}
      {exportAll}
      {onOpenAccount ? (
        <View style={styles.account}>
          <Button label={accountTexts.entry} variant="link" onPress={onOpenAccount} />
        </View>
      ) : null}
    </DrawerPage>
  );
}

const styles = StyleSheet.create({
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.s },
  // Tři sloupce jako v návrhu: základ pod třetinou, ať se s mezerami vejdou právě tři, a růst je
  // dorovná na stejnou šířku. Při velkém písmu dlaždice roste do výšky.
  cell: { flexBasis: '30%', flexGrow: 1 },
  row: { flexBasis: '100%' },
  account: { alignItems: 'center' },
});
