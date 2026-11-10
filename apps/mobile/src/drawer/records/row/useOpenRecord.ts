import { useRouter } from 'expo-router';
import { recordKind } from '../kinds/recordKinds';
import type { RecordRow } from '../recordSource';

/**
 * Otevření detailu záznamu firmy `companyId` podle jeho druhu z registru. `once` je obal odchodu
 * obrazovky (`useLeaveOnce`): druhé ťuknutí ani jiný odchod hned po něm už nic nepošle. Záznam
 * druhu bez detailu neotevře nic.
 */
export function useOpenRecord(companyId: string, once: (leave: () => void) => () => void): (row: RecordRow) => void {
  const router = useRouter();

  return (row) => {
    const href = recordKind(row.kind)?.detailHref?.(companyId, row);

    if (href !== undefined) once(() => router.navigate(href))();
  };
}
