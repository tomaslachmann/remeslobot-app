import { useState } from 'react';
import { isNetworkFailure } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';

type Read = { readonly data: unknown; readonly error: unknown; readonly errorUpdatedAt: number };

/**
 * Chyba čtení, o které má obrazovka mluvit. Síťová chyba nad daty, která už jsou vidět, mlčí, výpadek
 * řekne lišta (ADR 0043). Mlčí i po připojení, dokud ji nenahradí nový výsledek: lišta zhasne dřív,
 * než se dotaz rozběhne, a proužek by problikl a čtečka by ho ohlásila. Když selže i čtení po
 * připojení, proužek se ukáže: lišta nesvítí a nikdo jiný by to neřekl.
 */
export function useReadFailure({ data, error, errorUpdatedAt }: Read): unknown {
  const online = useOnline();
  const [outageAt, setOutageAt] = useState(0);
  if (!online && errorUpdatedAt !== outageAt) setOutageAt(errorUpdatedAt);
  const covered = data !== undefined && isNetworkFailure(error) && (!online || errorUpdatedAt <= outageAt);

  return covered ? null : error;
}
