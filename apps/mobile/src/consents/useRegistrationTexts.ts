import { useEffect, useState, useSyncExternalStore } from 'react';
import { useServices } from '../services/ServicesContext';
import { RegistrationTextsLoader, type TextsState } from './RegistrationTextsLoader';

/** Texty obrazovky registrace ze zdroje služeb a `reload` pro nové znění či „Zkusit znovu“. */
export function useRegistrationTexts(): { state: TextsState; reload: () => void } {
  const { registrationTexts } = useServices();
  const [loader] = useState(() => new RegistrationTextsLoader(registrationTexts));
  const state = useSyncExternalStore(loader.subscribe, loader.state);

  useEffect(() => {
    void loader.load();
  }, [loader]);

  return { state, reload: () => void loader.load() };
}
