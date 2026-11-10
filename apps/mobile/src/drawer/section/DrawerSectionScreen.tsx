import { useRouter } from 'expo-router';
import { useEffect } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { DrawerSearchBar } from '../search/DrawerSearchBar';
import type { DrawerSectionModule } from '../sections/drawerSection';
import { drawerSection } from '../sections/drawerSections';

/**
 * Přihrádka `name` šuplíku firmy `companyId` (#879, návrh 11). Jméno, které aplikace nezná
 * (novější server, odkaz zvenku), se neukáže a řemeslník se vrátí do celého šuplíku (rozhodnutí
 * zakladatele 10. 11. 2026): je-li celý šuplík pod přihrádkou, zásobník se k němu vrátí, jinak ho
 * přihrádka nahradí. „Šuplík“ vrací zpět jen jednou: druhé ťuknutí už druhé `back` nepošle.
 */
export function DrawerSectionScreen({ companyId, name }: { companyId: string; name: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const section = drawerSection(name);
  const unknown = section === null;

  useEffect(() => {
    if (unknown) router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/all', params: { company: companyId } });
  }, [unknown, router, companyId]);

  if (unknown) return null;

  return <DrawerSectionView section={section} onBack={once(() => router.back())} />;
}

type ViewProps = {
  section: DrawerSectionModule;
  onBack: () => void;
};

/**
 * Kostra přihrádky nad modulem odkudkoli (obrazovka, Storybook): pilulka zpět do šuplíku, název
 * přihrádky bez věty pod ním a prázdný stav z modulu. Podle jména se tu nic nevětví, všechno nese
 * modul. Počet vedle názvu („Lidé 24“), seznam a přepínač pohledu (`toggle`) přijdou s obsahem
 * každé přihrádky (TODO v jejím modulu, #288 až #295); do té doby kostra `toggle` nekreslí ani
 * nečte (rozhodnutí zakladatele 10. 11. 2026).
 */
export function DrawerSectionView({ section, onBack }: ViewProps) {
  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScrollView style={styles.fill} contentContainerStyle={styles.content}>
          <PageHeader title={section.title} back={{ label: drawerTexts.backToDrawer, title: drawerTexts.title, onPress: onBack }} />
          <EmptyState {...section.empty} />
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
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.s },
});
