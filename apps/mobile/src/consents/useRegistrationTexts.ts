import { useEffect, useSyncExternalStore } from 'react';
import type { TextsState } from './RegistrationTextsLoader';
import { useRegistrationFlow } from './RegistrationFlow';

/** Texty obrazovky registrace; obrazovka souhlasů je při otevření načte znovu (aktuální znění). */
export function useRegistrationTexts(): { state: TextsState; reload: () => void } {
  const { texts } = useRegistrationFlow();
  const state = useLoadedTexts();

  useEffect(() => {
    void texts.load();
  }, [texts]);

  return { state, reload: () => void texts.load() };
}

/** Už načtené texty registrace bez nového načtení, například pro obrazovku dokumentu. */
export function useLoadedTexts(): TextsState {
  const { texts } = useRegistrationFlow();

  return useSyncExternalStore(texts.subscribe, texts.state);
}
