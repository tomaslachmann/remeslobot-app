import { useRouter } from 'expo-router';
import { useEffect, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { Segment } from '@/ui/controls/segment/Segment';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import { DrawerNoticeProvider, DrawerNoticeStrip } from '../notice/DrawerNotice';
import { DrawerPage } from '../page/DrawerPage';
import { useDrawerQuestion, type DrawerQuestion } from '../search/ask/useDrawerQuestion';
import { DrawerSearchBar } from '../search/DrawerSearchBar';
import { drawerSearchHref } from '../search/result/drawerSearchHref';
import type { DrawerSectionModule, DrawerSectionToggle } from '../sections/drawerSection';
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
  /** Otázka Báře z lišty dole (`useDrawerQuestion`). */
  question: DrawerQuestion;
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
  const { toggle } = section;
  const [notice, setNotice] = useState<string | null>(null);
  const assistant = useAssistant();

  return (
    <DrawerNoticeProvider value={setNotice}>
      <DrawerPage
        bar={
          <View style={styles.bar}>
            <DrawerNoticeStrip message={notice} />
            <DrawerSearchBar question={question} />
          </View>
        }
      >
        <PageHeader title={forAssistant(section.title, assistant)} back={{ label: drawerTexts.backToDrawer, title: drawerTexts.title, onPress: onBack }} />
        {toggle ? <ToggledBody key={`${section.name}:${companyId}`} companyId={companyId} section={section} toggle={toggle} /> : <SectionBody companyId={companyId} section={section} view={null} />}
      </DrawerPage>
    </DrawerNoticeProvider>
  );
}

type BodyProps = {
  companyId: string;
  section: DrawerSectionModule;
  view: string | null;
};

/** Obsah přihrádky ze zvoleného pohledu; přihrádka bez obsahu ukáže svůj prázdný stav. */
function SectionBody({ companyId, section: { Content, empty }, view }: BodyProps) {
  return Content ? <Content companyId={companyId} view={view} /> : <EmptyState {...empty} />;
}

/**
 * Přepínač pohledu a pod ním tělo přihrádky se zvoleným pohledem. Volby dává modul hookem, proto
 * má přepínač vlastní komponentu s klíčem přihrádky a firmy: jiná přihrádka jsou jiné hooky a jiná
 * firma začíná znovu na první volbě. Dokud řemeslník nezvolil, platí první volba.
 */
function ToggledBody({ companyId, section, toggle }: Omit<BodyProps, 'view'> & { toggle: DrawerSectionToggle }) {
  const options = toggle.useOptions(companyId);
  const [chosen, setChosen] = useState<string | null>(null);
  const view = chosen ?? options[0]?.value ?? null;

  return (
    <>
      {view === null ? null : <Segment label={toggle.label} options={options} value={view} onChange={setChosen} />}
      <SectionBody companyId={companyId} section={section} view={view} />
    </>
  );
}

const styles = StyleSheet.create({ bar: { gap: spacing.s } });
