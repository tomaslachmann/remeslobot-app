import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';
import { answer } from '@/api/answer';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { useKeepDrawerSearch } from './useDrawerSearch';

/** Zrušení běžícího hledání křížkem v liště. */
export type DrawerSearchCancel = {
  /** Řekne serveru, že se hledání ruší. */
  readonly run: () => void;
  /** Zrušení je na cestě: křížek nejde ťuknout podruhé. */
  readonly pending: boolean;
  /** Proč se hledání nepovedlo zrušit; hledání běží dál a jde to zkusit znovu. */
  readonly failure: string | null;
};

/**
 * Zrušení hledání `searchId` firmy `companyId` (#924). Server vrátí hledání po zrušení (nebo, když
 * mezitím skončilo, takové, jaké je) a aplikace ho uloží stejně jako čtení: obrazovka ho hned ukáže
 * a lišta se vrátí do klidu, nebo ukáže odpověď, kterou Bára stihla podat. Nic nečeká ve frontě
 * (ADR 0043): opakované ťuknutí po výpadku nese stejný idempotenční klíč, takže se nezruší dvakrát.
 */
export function useCancelDrawerSearch(companyId: string, searchId: string): DrawerSearchCancel {
  const { api, newUuid } = useServices();
  const keep = useKeepDrawerSearch(companyId);
  const [write] = useState(() => new IdempotentWrite(newUuid));
  const { mutate, isPending, error } = useMutation({
    mutationFn: () => write.run((key) => answer(api.POST('/companies/{company}/drawer/searches/{search}/cancel', { params: { path: { company: companyId, search: searchId }, header: key.headers() } }))),
    onSuccess: keep,
    onError: (failure) => {
      if (!isTemporaryFailure(failure)) write.reset();
    },
    throwOnError: (failure) => !isRejection(failure),
  });

  return { run: () => mutate(), pending: isPending, failure: isRejection(error) ? error.message : null };
}
