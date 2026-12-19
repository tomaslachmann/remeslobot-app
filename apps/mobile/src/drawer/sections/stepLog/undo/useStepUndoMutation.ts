import { useQueryClient } from '@tanstack/react-query';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { isRejection, isTemporaryFailure, type Rejection } from '@/api/rejection';
import { useDrawerKey } from '../../../source/useDrawerRead';

/** Vrácení jednoho kroku: spustit, běží, a proč neprošlo (věta pro řemeslníka, nebo `null`). */
export type StepUndoMutation<Input> = { readonly run: (input: Input) => void; readonly running: boolean; readonly failure: string | null; readonly refresh: () => Promise<void> };

/**
 * Společná kostra vrácení kroku z deníku (zpráva `useUndoStep`, ostatní kroky `useUndoDrawerStep`): idempotenční
 * zápis ťuknutím (ADR 0043, po výpadku sítě stejný klíč, nic ve frontě), po odmítnutí i po vrácení se šuplík firmy
 * načte znovu, ať řádek ukáže, jak to doopravdy je. Varianta dodá jen požadavek, ohlášení po vrácení a větu odmítnutí.
 */
export function useStepUndoMutation<Input, Result>(
  companyId: string,
  request: (key: RequestKey, input: Input) => Promise<Result>,
  onUndone: (result: Result) => void,
  failureOf: (rejection: Rejection) => string,
): StepUndoMutation<Input> {
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const refresh = () => client.invalidateQueries({ queryKey: drawerKey });
  const { mutate, isPending, error } = useIdempotentMutation(async (key: RequestKey, input: Input) => {
    try {
      return await request(key, input);
    } catch (failure) {
      if (!isTemporaryFailure(failure)) void refresh();
      throw failure;
    }
  });

  return {
    run: (input) =>
      mutate(input, {
        onSuccess: async (result) => {
          onUndone(result);
          await refresh();
        },
      }),
    running: isPending,
    refresh,
    failure: isRejection(error) ? failureOf(error) : null,
  };
}
