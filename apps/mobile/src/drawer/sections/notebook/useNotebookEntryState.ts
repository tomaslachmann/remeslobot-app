import { useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { useDrawerKey } from '../../source/useDrawerRead';
import { recordId } from '../../records/recordSource';
import type { NotebookEntry, NotebookState } from './NotebookContent';

/** Odškrtnutí a vrácení věci: spustit, která věc zrovna běží a proč poslední pokus neprošel (věta pro řemeslníka, nebo `null`). */
export type EntryStateChange = {
  readonly change: (entry: NotebookEntry) => void;
  /** Adresa věci, jejíž změna právě běží, včetně znovunačtení zápisníku po odpovědi serveru. */
  readonly running: string | null;
  readonly failure: string | null;
};

/** Cílový stav po ťuknutí: otevřená se odškrtne, odškrtnutá se vrátí. */
export const targetState = ({ state }: NotebookEntry): NotebookState => (state === 'done' ? 'open' : 'done');

/**
 * Odškrtnutí a vrácení věci ťuknutím (`PUT …/drawer/notebook/entries/{entry}/state`, #1584). O tom, jestli jde, rozhoduje
 * server: zrušenou věc odmítne větou, kterou řádek řekne celou (kód `entry_cancelled`). Po úspěchu i po odmítnutí se šuplík
 * firmy načte znovu, ať seznam a dlaždice ukážou, jak věc doopravdy je. Bez signálu se nic neuloží a ťuknutí jde zopakovat
 * (ADR 0043); opakování téže věci nese stejný idempotenční klíč, jiná věc nový, ať se dvě různé akce neslijí v jednu.
 */
export function useNotebookEntryState(companyId: string): EntryStateChange {
  const { api } = useServices();
  const client = useQueryClient();
  const drawerKey = useDrawerKey(companyId, []);
  const [refreshing, setRefreshing] = useState<string | null>(null);
  const last = useRef<{ entry: string; state: NotebookState } | null>(null);
  const refresh = () => client.invalidateQueries({ queryKey: drawerKey });
  const { mutate, resetKey, isPending, variables, error } = useIdempotentMutation(async (key, { entry, state }: { entry: string; state: NotebookState }) => {
    try {
      return await answer(api.PUT('/companies/{company}/drawer/notebook/entries/{entry}/state', { params: { path: { company: companyId, entry: recordId(entry) }, header: key.headers() }, body: { state } }));
    } catch (failure) {
      if (!isTemporaryFailure(failure)) void refresh();
      throw failure;
    }
  });

  return {
    change: (entry) => {
      const next = { entry: entry.entry, state: targetState(entry) };
      if (last.current?.entry !== next.entry || last.current.state !== next.state) resetKey();
      last.current = next;
      mutate(next, {
        // Řádek zůstává neaktivní i během znovunačtení: dokud neskončí, `mutate` další ťuknutí zahazuje, a to nesmí být tiché.
        onSuccess: async () => {
          setRefreshing(next.entry);
          try {
            await refresh();
          } finally {
            setRefreshing(null);
          }
        },
      });
    },
    running: isPending ? (variables?.entry ?? null) : refreshing,
    failure: isRejection(error) ? error.message : null,
  };
}
