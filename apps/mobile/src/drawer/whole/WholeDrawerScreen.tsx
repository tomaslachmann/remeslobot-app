import { useRouter } from 'expo-router';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { AskBar } from '@/ui/bar/AskBar';
import { DrawerTile } from '@/ui/drawer/drawerTile/DrawerTile';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { drawerSectionLook } from '../sections/drawerSections';
import { useDrawer, type DrawerState } from '../source/useDrawer';
import { DrawerStatus } from '../status/DrawerStatus';

const noop = () => undefined;

/** Celý šuplík (#878, návrh 10b): devět pevných přihrádek jako dlaždice. „Zpět k Báře“ vrací do rozhovoru. */
export function WholeDrawerScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const state = useDrawer(companyId);

  // TODO(#879): ťuknutí na dlaždici otevře přihrádku.
  return <WholeDrawerView state={state} onBack={() => router.back()} onOpenSection={noop} />;
}

type ViewProps = {
  state: DrawerState;
  onBack: () => void;
  onOpenSection: (name: string) => void;
};

/**
 * Podoba celého šuplíku nad daty odkudkoli (obrazovka, Storybook). Dlaždice jsou v pořadí, v jakém
 * přihrádky poslal server; aplikace je neřadí, takže se po změně dat nepřeskládají. Jméno, které
 * aplikace nezná, dlaždici nemá (TODO(#879): neznámá přihrádka). Lišta hledání je zatím v klidu
 * a nic nepřijme. TODO(#849): hledání přes Báru.
 */
export function WholeDrawerView({ state, onBack, onOpenSection }: ViewProps) {
  const { drawer } = state;

  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScrollView style={styles.fill} contentContainerStyle={styles.content}>
          <PageHeader title={drawerTexts.title} lead={drawerTexts.lead} back={{ label: drawerTexts.back, onPress: onBack }} />
          <DrawerStatus state={state} />
          {drawer ? (
            <View style={styles.grid}>
              {drawer.sections.map(({ name }) => {
                const look = drawerSectionLook(name);

                return look ? (
                  <View key={name} style={styles.cell}>
                    <DrawerTile icon={look.icon} title={look.title} onPress={() => onOpenSection(name)} />
                  </View>
                ) : null;
              })}
            </View>
          ) : null}
        </ScrollView>
        <View style={styles.bar}>
          <AskBar kind="search" text="" disabled onChangeText={noop} onSend={noop} onMicrophonePress={noop} onCancelRecording={noop} onLockRecording={noop} />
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
  // Tři sloupce jako v návrhu; při velkém písmu dlaždice roste do výšky.
  cell: { flexBasis: '30%', flexGrow: 1 },
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
