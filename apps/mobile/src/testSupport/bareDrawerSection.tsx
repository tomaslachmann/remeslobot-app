import { useRouter } from 'expo-router';
import { useDrawerQuestion } from '@/drawer/search/ask/useDrawerQuestion';
import { drawerSearchHref } from '@/drawer/search/result/drawerSearchHref';
import { DrawerSectionView } from '@/drawer/section/DrawerSectionScreen';
import type { DrawerSectionModule } from '@/drawer/sections/drawerSection';
import { drawerSection } from '@/drawer/sections/drawerSections';
import { wholeDrawerHref } from '@/drawer/whole/wholeDrawerHref';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';

/**
 * Přihrádka `name` z registru bez obsahu: kostra ukáže její prázdný stav a nic nečte. Testy kostry a lišty hledání
 * ji berou, protože každá přihrádka už má obsah, který čte ze serveru, a ten do testů kostry nepatří.
 */
export function bareDrawerSection(name: string): DrawerSectionModule {
  const section = drawerSection(name);
  if (section === null) throw new Error(`Přihrádka ${name} není v registru.`);
  const { Content: _content, ...bare } = section;

  return bare;
}

/**
 * Kostra přihrádky bez obsahu s lištou hledání jako na obrazovce: otázka jde Báře s touhle přihrádkou a výsledek se otevře nad ní. Zapojení opakuje `DrawerSectionScreen`, protože ta bere přihrádku z registru podle jména a nejde jí podstrčit modul bez obsahu;
 * sdílet ho by znamenalo sáhnout do produkční obrazovky kvůli testům.
 */
export function BareDrawerSectionScreen({ companyId, name }: { companyId: string; name: string }) {
  const router = useRouter();
  const once = useLeaveOnce();
  const section = bareDrawerSection(name);
  const question = useDrawerQuestion(companyId, section, (search) => router.push(drawerSearchHref(companyId, search.id)));

  return <DrawerSectionView companyId={companyId} section={section} question={question} onBack={once(() => router.dismissTo(wholeDrawerHref(companyId)))} />;
}
