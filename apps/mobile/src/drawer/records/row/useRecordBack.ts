import { useRouter } from 'expo-router';
import { drawerTexts } from '../../drawerTexts';
import type { RecordOrigin } from './recordOrigin';

/** Pilulka zpět z detailu záznamu: popisek pro čtečku, text na pilulce a co ťuknutí udělá. */
export type RecordBack = { label: string; title: string; onPress: () => void };

/**
 * Kam vede „zpět“ z detailu záznamu. Otevřel-li ho výsledek hledání (`origin`), vrací pilulka
 * „Hledání“ o krok zpátky na výsledek s odpovědí Báry. Jinak (z přihrádky, odkazem zvenku) je to
 * `home`: přihrádka, do které detail patří. Odejít jde jen jednou (`once`, `useLeaveOnce`).
 */
export function useRecordBack(origin: RecordOrigin | undefined, once: (leave: () => void) => () => void, home: Omit<RecordBack, 'onPress'> & { leave: () => void }): RecordBack {
  const router = useRouter();

  if (origin === undefined) return { label: home.label, title: home.title, onPress: once(home.leave) };

  return { ...drawerTexts.records.backFrom[origin], onPress: once(() => router.back()) };
}
