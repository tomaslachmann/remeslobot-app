import { useState } from 'react';
import type { Rejection } from '@/api/rejection';
import { isOnline } from '@/connectivity/onlineSignal';

/** Výpadek přerušil čtení zúžení `wanted`; obrazovka se vrátila k tomu, co bylo vidět předtím. */
export type NarrowFailure = { readonly failure: Rejection; readonly wanted: string | null };

/** Co obrazovka o zobrazeném zúžení ví: má jeho zprávy a umí je načíst znovu. */
type Shown = { readonly hasMessages: boolean; readonly reload: () => void };

type Narrowing = {
  readonly jobId: string | null;
  /** Zúžení, jehož zprávy byly vidět, než je nové zúžení nahradilo; `null`, když není kam se vrátit. */
  readonly fallback: { readonly jobId: string | null } | null;
  readonly failure: NarrowFailure | null;
};

/**
 * Zúžení historie na zakázku (`null` = všechno). Zprávy každého zúžení drží cache, tady je jen to,
 * které je vidět, a kam se vrátit: bez signálu ťuknutí na filtr nic nesmaže a nic nenačítá, a když
 * výpadek přeruší čtení nového zúžení, vrátí se to, co bylo vidět naposledy (ADR 0043). Úspěšné
 * čtení zobrazeného zúžení návrat zapomene (`forgetFallback`).
 */
export function useNarrowing(initial: string | null, shown: () => Shown) {
  const [state, setState] = useState<Narrowing>({ jobId: initial, fallback: null, failure: null });

  const back = (failure: NarrowFailure | null) => {
    const { fallback } = state;
    if (fallback === null) return false;
    setState({ jobId: fallback.jobId, fallback: null, failure });

    return true;
  };

  const narrow = (jobId: string | null) => {
    const { hasMessages, reload } = shown();
    if (!isOnline() && (hasMessages || state.fallback !== null)) {
      back(null);

      return;
    }
    if (jobId !== state.jobId) {
      setState({ jobId, fallback: hasMessages ? { jobId: state.jobId } : state.fallback, failure: null });
    } else if (!hasMessages) {
      // Zvolené zúžení bez zpráv (čtení spadlo): klíč se nemění, načte se znovu.
      setState({ ...state, failure: null });
      reload();
    }
  };

  return {
    jobId: state.jobId,
    failure: state.failure,
    narrow,
    /** Čtení zobrazeného zúžení spadlo na výpadku: vrátí poslední zobrazené; „Zkusit znovu“ pak zkusí to zúžení. */
    interrupted: (failure: Rejection) => back({ failure, wanted: state.jobId }),
    /** Zobrazené zúžení má zprávy: není kam se vracet. Volá se při renderu. */
    forgetFallback: (hasMessages: boolean) => {
      if (hasMessages && state.fallback !== null) setState({ ...state, fallback: null });
    },
    clearFailure: () => {
      if (state.failure !== null) setState({ ...state, failure: null });
    },
  };
}
