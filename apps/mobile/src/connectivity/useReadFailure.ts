import { useState } from 'react';
import { coveredByOfflineBar } from './coveredByOfflineBar';
import { useOnline } from './useOnline';

type Read = { readonly data: unknown; readonly error: unknown; readonly errorUpdateCount: number };

/**
 * Chyba čtení, o které má obrazovka mluvit. Síťová chyba nad daty, která už jsou vidět, mlčí, výpadek
 * řekne lišta (ADR 0043). Mlčí i po připojení, dokud ji nenahradí nový výsledek: lišta zhasne dřív,
 * než se dotaz rozběhne, a proužek by problikl a čtečka by ho ohlásila. Když selže i čtení po
 * připojení, proužek se ukáže: lišta nesvítí a nikdo jiný by to neřekl. Novou chybu pozná podle
 * počtu chyb dotazu, ne podle času: dvě chyby ve stejné milisekundě (i se zastaveným časem v testu)
 * by čas nerozlišil.
 */
export function useReadFailure({ data, error, errorUpdateCount }: Read): unknown {
  const online = useOnline();
  const [outageCount, setOutageCount] = useState(0);
  if (!online && errorUpdateCount !== outageCount) setOutageCount(errorUpdateCount);

  return coveredByOfflineBar(online && errorUpdateCount > outageCount, error, data !== undefined) ? null : error;
}
