import { useEffect, useState, useSyncExternalStore } from 'react';
import { RegistrationTextsLoader, type TextsState } from '../../consents/RegistrationTextsLoader';
import { useServices } from '../../services/ServicesContext';

/**
 * Dokumenty k přečtení pro přihlášeného uživatele (#342): aktuální znění z `GET /legal-documents`,
 * stejně jako při registraci. Načte je při zobrazení; `reload` je načte znovu („Zkusit znovu“).
 */
export function useReadableDocuments(): { state: TextsState; reload: () => void } {
  const { registrationTexts } = useServices();
  const [loader] = useState(() => new RegistrationTextsLoader(registrationTexts));
  const state = useSyncExternalStore(loader.subscribe, loader.state);

  useEffect(() => {
    void loader.load();
  }, [loader]);

  return { state, reload: () => void loader.load() };
}
