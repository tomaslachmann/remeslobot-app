import { useEffect, useState } from 'react';
import { useServices } from '../services/ServicesContext';
import type { RegistrationTexts } from './RegistrationTexts';

/** Texty obrazovky registrace ze zdroje služeb; `null`, dokud se nenačtou. */
export function useRegistrationTexts(): { texts: RegistrationTexts | null; failed: boolean } {
  const { registrationTexts } = useServices();
  const [texts, setTexts] = useState<RegistrationTexts | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let active = true;
    registrationTexts.load().then(
      (loaded) => active && setTexts(loaded),
      () => active && setFailed(true),
    );

    return () => {
      active = false;
    };
  }, [registrationTexts]);

  return { texts, failed };
}
