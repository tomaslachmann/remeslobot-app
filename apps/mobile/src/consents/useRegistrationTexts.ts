import { useCallback, useEffect, useState } from 'react';
import { useServices } from '../services/ServicesContext';
import type { RegistrationTexts } from './RegistrationTexts';

/**
 * Texty obrazovky registrace ze zdroje služeb; `null`, dokud se nenačtou. `reload` je načte
 * znovu (nové znění souhlasů); do té doby zůstanou původní, při chybě `failed`.
 */
export function useRegistrationTexts(): { texts: RegistrationTexts | null; failed: boolean; reload: () => void } {
  const { registrationTexts } = useServices();
  const [texts, setTexts] = useState<RegistrationTexts | null>(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;
    registrationTexts.load().then(
      (loaded) => {
        if (!active) return;
        setTexts(loaded);
        setFailed(false);
      },
      () => {
        if (!active) return;
        setTexts(null);
        setFailed(true);
      },
    );

    return () => {
      active = false;
    };
  }, [registrationTexts, attempt]);

  const reload = useCallback(() => setAttempt((count) => count + 1), []);

  return { texts, failed, reload };
}
