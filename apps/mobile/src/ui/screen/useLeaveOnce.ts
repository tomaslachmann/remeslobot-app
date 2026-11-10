import { useIsFocused } from 'expo-router';
import { useCallback, useEffect, useRef } from 'react';

/**
 * Odchod z obrazovky jen jednou. Druhé ťuknutí, než přechod doběhne (rukavice, dvojklik, křížek
 * a hned ztmavení), by routeru poslalo druhé `back` nebo `replace` a zavřelo i obrazovku pod ní.
 * Vrací obal: kterýkoli zabalený odchod projde první, ostatní už ne, dokud se na obrazovku
 * uživatel nevrátí.
 */
export function useLeaveOnce(): (leave: () => void) => () => void {
  const focused = useIsFocused();
  const left = useRef(false);

  useEffect(() => {
    if (focused) left.current = false;
  }, [focused]);

  return useCallback(
    (leave) => () => {
      if (left.current) return;
      left.current = true;
      leave();
    },
    [],
  );
}
