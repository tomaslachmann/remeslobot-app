import { useRouter } from 'expo-router';
import { useCallback } from 'react';
import { recordKind } from '../kinds/recordKinds';
import type { RecordRow } from '../recordSource';
import { withOrigin, type RecordOrigin } from './recordOrigin';

/**
 * Otevření detailu záznamu firmy `companyId` podle jeho druhu z registru. `once` je obal odchodu
 * obrazovky (`useLeaveOnce`): druhé ťuknutí ani jiný odchod hned po něm už nic nepošle. Záznam
 * druhu bez detailu neotevře nic. `origin` řekne detailu, že ho otevřel výsledek hledání, ať ho
 * pilulka zpět vrátí tam (`useRecordExits`); z přihrádky se neuvádí. Funkce je stálá, dokud se
 * nezmění firma, obal ani původ, ať karta v `memo` (`JobCard`) nemusí znovu kreslit.
 */
export function useOpenRecord(companyId: string, once: (leave: () => void) => () => void, origin?: RecordOrigin): (row: RecordRow) => void {
  const router = useRouter();

  return useCallback(
    (row: RecordRow) => {
      const href = recordKind(row.kind)?.detailHref?.(companyId, row);

      if (href !== undefined) once(() => router.navigate(origin === undefined ? href : withOrigin(href, origin)))();
    },
    [companyId, once, origin, router],
  );
}
