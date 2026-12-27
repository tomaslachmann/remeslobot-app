import { useEffect, useState } from 'react';
import { AppState } from 'react-native';
import { useServices } from '@/services/ServicesContext';
import { speechPlayer, type Playback } from './speechPlayer';

/**
 * Čtení uložených odpovědí nahlas (#2446), vždy jen na ťuknutí. Odchod z rozhovoru i z aplikace ho zastaví;
 * psaní, mikrofon a odeslání zprávy zastaví obrazovka přes `stop`.
 * Přehrávač neřekne, proč server zvuk nedal, proto se po selhání přes `refresh` znovu načte, jestli číst vůbec jde (#2471). TODO(#282): po mluvené zprávě mluví parťák sám.
 */
export function useSpeech(company: string, focused: boolean, refresh: () => Promise<unknown>) {
  const { session, speech } = useServices();
  const [state, setState] = useState<Playback>('idle');
  const [player] = useState(() => speechPlayer(speech.prepare, setState));
  const { url } = speech;

  useEffect(() => {
    if (url === null || !focused) return;
    const subscription = AppState.addEventListener('change', (next) => {
      if (next !== 'active') player.stop();
    });

    return () => {
      subscription.remove();
      player.stop();
    };
  }, [url, focused, player]);

  useEffect(() => {
    if (state === 'failed') void refresh();
  }, [state, refresh]);

  const read = (entryId: string) => {
    const token = session.token();
    if (token === null) return;
    void player.play({ uri: `${url}/companies/${company}/speech/${entryId}.wav`, headers: { Authorization: `Bearer ${token}` } });
  };

  return { state, read: url === null ? undefined : read, stop: player.stop };
}
