import { useEffect, useState } from 'react';
import { AppState } from 'react-native';

/**
 * Číslo, které vzroste při každém návratu aplikace z pozadí. Spojení se tím obnoví hned: v pozadí
 * mohlo potichu umřít a čekání na další pokus by trvalo až 30 s.
 */
export function useForegroundRound() {
  const [round, setRound] = useState(0);

  useEffect(() => {
    let previous = AppState.currentState;
    const subscription = AppState.addEventListener('change', (status) => {
      if (status === 'active' && previous === 'background') setRound((current) => current + 1);
      previous = status;
    });

    return () => subscription.remove();
  }, []);

  return round;
}
