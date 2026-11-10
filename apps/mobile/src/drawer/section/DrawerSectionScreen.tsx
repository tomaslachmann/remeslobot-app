import { useRouter } from 'expo-router';
import { useEffect, useState } from 'react';
import { Platform, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Segment } from '@/ui/controls/segment/Segment';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { useDrawerQuestion, type DrawerQuestion } from '../search/ask/useDrawerQuestion';
import { DrawerSearchBar } from '../search/DrawerSearchBar';
import { drawerSearchHref } from '../search/result/drawerSearchHref';
import type { DrawerSectionModule } from '../sections/drawerSection';
import { drawerSection } from '../sections/drawerSections';
import { wholeDrawerHref } from '../whole/wholeDrawerHref';

/**
 * Přihrádka `name` šuplíku firmy `companyId` (#879, návrh 11). „Šuplík“ vede do celého šuplíku
 * vždycky: je-li pod přihrádkou, zásobník se k němu vrátí, jinak (přihrádka otevřená odkazem
 * zvenku) ho přihrádka nahradí. Odejít jde jen jednou, druhé ťuknutí už nic nepošle. Jméno, které
 * aplikace nezná (novější server, odkaz zvenku), se neukáže a řemeslník se stejnou cestou vrátí
 * do celého šuplíku sám (rozhodnutí zakladatele 10. 11. 2026). Otázka z lišty jde Báře s touhle
 * přihrádkou a její výsledek se otevře nad přihrádkou (#849).
 */
export function DrawerSectionScreen({ companyId, name }: { companyId: string; name: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const section = drawerSection(name);
  const unknown = section === null;
  const question = useDrawerQuestion(companyId, section, (search) => router.push(drawerSearchHref(companyId, search.id)));

  useEffect(() => {
    if (unknown) router.dismissTo(wholeDrawerHref(companyId));
  }, [unknown, router, companyId]);

  if (unknown) return null;

  return <DrawerSectionView companyId={companyId} section={section} question={question} onBack={once(() => router.dismissTo(wholeDrawerHref(companyId)))} />;
}

type ViewProps = {
  companyId: string;
  section: DrawerSectionModule;
  /** Otázka Báře z lišty dole; bez ní lišta nic nepřijme. */
  question?: DrawerQuestion;
  onBack: () => void;
};

/**
 * Kostra přihrádky nad modulem odkudkoli (obrazovka, Storybook): pilulka zpět do šuplíku, název
 * přihrádky bez věty pod ním, přepínač pohledu a obsah z modulu. Podle jména se tu nic nevětví,
 * všechno nese modul: přepínač kreslí jen přihrádka, která ho deklaruje, a začíná na první volbě;
 * přihrádka bez obsahu ukáže svůj prázdný stav. Počet vedle názvu („Lidé 24“) přijde s obsahem
 * každé přihrádky (TODO v jejím modulu, #288 až #295).
 */
export function DrawerSectionView({ companyId, section, question, onBack }: ViewProps) {
  const { toggle, Content } = section;
  const [view, setView] = useState(toggle?.options[0]?.value ?? null);

  return (
    <View style={styles.screen}>
      <SafeAreaView edges={['top', 'left', 'right', 'bottom']} style={styles.fill}>
        <ScreenKeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.fill}>
          <ScrollView style={styles.fill} contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
            <PageHeader title={section.title} back={{ label: drawerTexts.backToDrawer, title: drawerTexts.title, onPress: onBack }} />
            {toggle && view !== null ? <Segment label={toggle.label} options={toggle.options} value={view} onChange={setView} /> : null}
            {Content ? <Content companyId={companyId} view={view} /> : <EmptyState {...section.empty} />}
          </ScrollView>
          <View style={styles.bar}>
            <DrawerSearchBar question={question} />
          </View>
        </ScreenKeyboardAvoidingView>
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
