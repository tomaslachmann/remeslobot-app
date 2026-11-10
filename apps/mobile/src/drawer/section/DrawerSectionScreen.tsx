import { useRouter } from 'expo-router';
import { useEffect, useState, type ReactNode } from 'react';
import { Segment } from '@/ui/controls/segment/Segment';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../drawerTexts';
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
  const body = (view: string | null) => (Content ? <Content companyId={companyId} view={view} /> : <EmptyState {...section.empty} />);

  return (
    <DrawerPage bar={<DrawerSearchBar question={question} />}>
      <PageHeader title={section.title} back={{ label: drawerTexts.backToDrawer, title: drawerTexts.title, onPress: onBack }} />
      {toggle ? <ToggledBody key={section.name} companyId={companyId} toggle={toggle} body={body} /> : body(null)}
    </DrawerPage>
  );
}

type ToggledProps = {
  companyId: string;
  toggle: DrawerSectionToggle;
  /** Co je pod přepínačem při zvoleném pohledu. */
  body: (view: string | null) => ReactNode;
};

/**
 * Přepínač pohledu a pod ním tělo přihrádky se zvoleným pohledem. Volby dává modul hookem, proto
 * má přepínač vlastní komponentu s klíčem přihrádky: jiná přihrádka jsou jiné hooky. Dokud
 * řemeslník nezvolil, platí první volba.
 */
function ToggledBody({ companyId, toggle, body }: ToggledProps) {
  const options = toggle.useOptions(companyId);
  const [chosen, setChosen] = useState<string | null>(null);
  const view = chosen ?? options[0]?.value ?? null;

  return (
    <>
      {view === null ? null : <Segment label={toggle.label} options={options} value={view} onChange={setChosen} />}
      {body(view)}
    </>
  );
}
