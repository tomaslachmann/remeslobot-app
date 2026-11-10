import { useMutation } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { IdempotentWrite } from './IdempotentWrite';
import type { RequestKey } from './RequestKey';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';

/**
 * Zápis ťuknutím nad TanStack Query s idempotenčním klíčem (ADR 0043). Opakování téže akce po
 * výpadku nese stejný klíč, takže se neprovede dvakrát. Odmítnutí má server pod klíčem uložené,
 * další pokus po něm je proto nová akce s novým klíčem; `resetKey` začne novou akci i po změně
 * vstupu. Odmítnutí z API je `error` (`isRejection`), cokoli jiného je chyba v kódu a dotaz ji
 * vyhodí při renderu, ať ji chytí error boundary.
 *
 * Dokud předchozí volání `mutate` neskončí (i s `onSuccess`, který může být asynchronní), další se
 * ignoruje: stav `isPending` se promítne do obrazovky až o chvíli později, dvě ťuknutí těsně za sebou
 * by jinak odeslala dva požadavky.
 *
 * Pro zápisy přes TanStack Query (výsledek jde do cache). Zápis, který vrací výsledek místo vyhození
 * odmítnutí a drží vlastní `busy`, je `useIdempotentWrite`; oba stojí na {@link IdempotentWrite}.
 */
export function useIdempotentMutation<Variables, Result>(request: (key: RequestKey, variables: Variables) => Promise<Result>) {
  const { newUuid } = useServices();
  const [write] = useState(() => new IdempotentWrite(newUuid));
  const mutation = useMutation({
    mutationFn: (variables: Variables) => write.run((key) => request(key, variables)),
    onError: (failure) => {
      if (!isTemporaryFailure(failure)) write.reset();
    },
    throwOnError: (failure) => !isRejection(failure),
  });

  const running = useRef(false);
  const mutate = (variables: Variables, { onSuccess }: { onSuccess?: (result: Result) => void | Promise<void> } = {}) => {
    if (running.current) return;
    running.current = true;
    mutation.mutate(variables, {
      onSuccess: async (result) => {
        try {
          await onSuccess?.(result);
        } finally {
          running.current = false;
        }
      },
      onError: () => {
        running.current = false;
      },
    });
  };

  return { ...mutation, mutate, resetKey: () => write.reset() };
}
