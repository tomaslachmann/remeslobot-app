import { useEffect, useSyncExternalStore } from 'react';
import type { RegistrationTextsLoader, TextsState } from './RegistrationTextsLoader';

/** Stav textů z loaderu bez nového načtení, například pro obrazovku dokumentu při registraci. */
export function useTextsState(loader: RegistrationTextsLoader): TextsState {
  return useSyncExternalStore(loader.subscribe, loader.state);
}

/** Texty z loaderu: načte je při zobrazení (aktuální znění) a `reload` je načte znovu („Zkusit znovu“). */
export function useTextsOf(loader: RegistrationTextsLoader): { state: TextsState; reload: () => void } {
  const state = useTextsState(loader);

  useEffect(() => {
    void loader.load();
  }, [loader]);

  return { state, reload: () => void loader.load() };
}
