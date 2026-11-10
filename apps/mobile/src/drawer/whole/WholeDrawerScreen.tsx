import { useRouter } from 'expo-router';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { DrawerTile } from '@/ui/drawer/drawerTile/DrawerTile';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { DrawerSearchBar } from '../search/DrawerSearchBar';
import { drawerSection } from '../sections/drawerSections';
import { useDrawer, type DrawerState } from '../source/useDrawer';
import { DrawerStatus } from '../status/DrawerStatus';

const COLUMNS = 3;

/**
 * Celý šuplík (#878, návrh 10b): devět pevných přihrádek jako dlaždice. Ťuknutí na dlaždici otevře
 * přihrádku (#879) a „Zpět k Báře“ vrací do rozhovoru. Odejít jde jen jednou: druhé ťuknutí už
 * druhou přihrádku neotevře ani druhé `back` nepošle.
 */
export function WholeDrawerScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const state = useDrawer(companyId);
  const once = useLeaveOnce();

  const openSection = (name: string) =>
    once(() => router.navigate({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: name } }))();

  return <WholeDrawerView state={state} onBack={once(() => router.back())} onOpenSection={openSection} />;
}

type ViewProps = {
  state: DrawerState;
  onBack: () => void;
  /** Bez něj dlaždice není tlačítko, jen se čte. */
  onOpenSection?: (name: string) => void;
};

/**
 * Podoba celého šuplíku nad daty odkudkoli (obrazovka, Storybook). Dlaždice jsou v pořadí, v jakém
 * přihrádky poslal server; aplikace je neřadí, takže se po změně dat nepřeskládají. Jméno, které
 * aplikace nezná (novější server), dlaždici nemá: neznámá přihrádka se neukazuje (rozhodnutí
 * zakladatele 10. 11. 2026). Údaj na dlaždici skládá modul z počtu ze serveru; přihrádka, která
 * ho nemá, ukáže jen název. Dlaždice drží šířku třetiny řádku při jakémkoli počtu: neúplný
 * poslední řádek doplní prázdná místa.
 *
 * TODO(#71): karta „Odnes si všechno“ pod dlaždicemi (návrh 10b).
 * TODO(#315): karta „Účet a předplatné“ pod dlaždicemi (návrh 10b); obrazovku účtu dodá #315.
 */
export function WholeDrawerView({ state, onBack, onOpenSection }: ViewProps) {
  const { drawer } = state;
  const known = (drawer?.sections ?? []).flatMap(({ name, count }) => {
    const section = drawerSection(name);

    return section ? [{ ...section, count: count === undefined ? undefined : section.tileCount?.(count) }] : [];
  });
  const spare = (COLUMNS - (known.length % COLUMNS)) % COLUMNS;

  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScrollView style={styles.fill} contentContainerStyle={styles.content}>
          <PageHeader title={drawerTexts.title} lead={drawerTexts.lead} back={{ label: drawerTexts.back, onPress: onBack }} />
          <DrawerStatus state={state} />
          {drawer ? (
            <View style={styles.grid}>
              {known.map(({ name, icon, title, count }) => (
                <View key={name} style={styles.cell}>
                  <DrawerTile icon={icon} title={title} {...(count === undefined ? {} : { count })} onPress={onOpenSection && (() => onOpenSection(name))} />
                </View>
              ))}
              {Array.from({ length: spare }, (_, index) => (
                <View key={index} style={styles.cell} />
              ))}
            </View>
          ) : null}
        </ScrollView>
        <View style={styles.bar}>
          <DrawerSearchBar />
        </View>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.fill.paper },
  fill: { flex: 1 },
  content: { paddingTop: spacing.xxs, paddingHorizontal: spacing.l, paddingBottom: spacing.l, gap: spacing.m },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.s },
  // Tři sloupce jako v návrhu: základ pod třetinou, ať se s mezerami vejdou právě tři, a růst je
  // dorovná na stejnou šířku. Při velkém písmu dlaždice roste do výšky.
  cell: { flexBasis: '30%', flexGrow: 1 },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
