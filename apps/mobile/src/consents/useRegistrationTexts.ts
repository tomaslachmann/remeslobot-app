import type { TextsState } from './RegistrationTextsLoader';
import { useRegistrationFlow } from './RegistrationFlow';
import { useTextsOf, useTextsState } from './useTextsOf';

/** Texty obrazovky registrace; obrazovka souhlasů je při otevření načte znovu (aktuální znění). */
export function useRegistrationTexts(): { state: TextsState; reload: () => void } {
  return useTextsOf(useRegistrationFlow().texts);
}

/** Už načtené texty registrace bez nového načtení, například pro obrazovku dokumentu. */
export function useLoadedTexts(): TextsState {
  return useTextsState(useRegistrationFlow().texts);
}
