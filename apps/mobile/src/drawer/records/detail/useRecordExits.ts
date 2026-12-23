import { useRouter } from 'expo-router';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../../sections/drawerSection';
import type { RecordOrigin } from '../row/recordOrigin';

/** Pilulka zpět z detailu záznamu: popisek pro čtečku, text na pilulce a co ťuknutí udělá. */
export type RecordBack = { label: string; title: string; onPress: () => void };

/** Kam se jde z detailu záznamu: zpátky (pilulka) a do místnosti, zúžené na zakázku `jobId`, když ji detail zná. */
export type RecordExits = { readonly back: RecordBack; readonly openRoom: (roomId: string, jobId?: string) => void };

/**
 * Odchody z detailu záznamu firmy `companyId`, který patří do přihrádky `section` (`backLabel` je
 * popisek pilulky pro čtečku). Otevřel-li detail výsledek hledání (`origin`), vrací pilulka
 * „Hledání“ o krok zpátky na výsledek s odpovědí Báry. Jinak vede do přihrádky vždycky: je-li
 * pod detailem, zásobník se k ní vrátí, jinak (odkaz zvenku) ji detail nahradí. Z místnosti se
 * jde zpět sem. Odejít jde jen jednou (`useLeaveOnce`), druhé ťuknutí už nic nepošle.
 */
export function useRecordExits(companyId: string, origin: RecordOrigin | undefined, section: Pick<DrawerSectionModule, 'name' | 'title'>, backLabel: string): RecordExits {
  const router = useRouter();
  const once = useLeaveOnce();
  const assistant = useAssistant();
  const back =
    origin === undefined
      ? { label: backLabel, title: forAssistant(section.title, assistant), onPress: once(() => router.dismissTo({ pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: companyId, section: section.name } })) }
      : { ...drawerTexts.records.backFrom[origin], onPress: once(() => router.back()) };

  return {
    back,
    openRoom: (room, job) => once(() => router.navigate({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room, ...(job === undefined ? {} : { job }) } }))(),
  };
}
