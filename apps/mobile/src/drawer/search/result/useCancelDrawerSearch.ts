import { useQueryClient } from '@tanstack/react-query';
import { useRef } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { drawerTexts } from '../../drawerTexts';
import { useKeepDrawerSearch, useDrawerSearchKey, type DrawerSearch } from './useDrawerSearch';

/** Zrušení běžícího hledání křížkem v liště. */
export type DrawerSearchCancel = {
  /** Řekne serveru, že se hledání ruší. */
  readonly run: () => void;
  /** Křížek nejde ťuknout: zrušení je na cestě, nebo aplikace není online. */
  readonly disabled: boolean;
  /** Proč se hledání nepovedlo zrušit; hledání běží dál a jde to zkusit znovu. */
  readonly failure: string | null;
};

/**
 * Zrušení hledání `searchId` firmy `companyId` (#924). Server vrátí hledání po zrušení (nebo, když
 * mezitím skončilo, takové, jaké je) a aplikace ho po zrušení rozběhnutého čtení uloží: obrazovka ho hned ukáže
 * a lišta se vrátí do klidu, nebo ukáže odpověď, kterou Bára stihla podat. Bez signálu křížek
 * nejde ťuknout a nic nečeká ve frontě (ADR 0043); opakované ťuknutí po výpadku nese stejný
 * idempotenční klíč, takže se nezruší dvakrát.
 */
export function useCancelDrawerSearch(companyId: string, searchId: string): DrawerSearchCancel {
  const { api } = useServices();
  const online = useOnline();
  const client = useQueryClient();
  const keep = useKeepDrawerSearch(companyId);
  const readKey = useDrawerSearchKey(companyId, searchId);
  const { mutate, isPending, error } = useIdempotentMutation((key) =>
    answer(api.POST('/companies/{company}/drawer/searches/{search}/cancel', { params: { path: { company: companyId, search: searchId }, header: key.headers() } })),
  );

  const done = async (search: DrawerSearch) => {
    // Čtení, které začalo před zrušením, by svou opožděnou odpovědí přepsalo uložené hledání starším stavem.
    await client.cancelQueries({ queryKey: readKey });
    keep(search);
    // Hledání, které mezitím skončilo, se nezmění a ukáže se jeho odpověď; zrušení se neohlašuje.
    if (search.state === 'cancelled') announce(drawerTexts.search.cancelled);
  };

  // Druhé ťuknutí dřív, než se překreslí zakázaný křížek, nic neodešle (stav by přišel pozdě).
  const running = useRef(false);
  const run = () => {
    if (running.current) return;
    running.current = true;
    mutate(undefined, { onSuccess: done, onSettled: () => (running.current = false) });
  };

  return { run, disabled: isPending || !online, failure: isRejection(error) ? error.message : null };
}
