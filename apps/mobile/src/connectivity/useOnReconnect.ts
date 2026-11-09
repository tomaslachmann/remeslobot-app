import { onlineManager } from '@tanstack/react-query';
import { useEffect } from 'react';

/**
 * Zavolá `action`, když se aplikace po výpadku vrátí online. Pro to, co není dotaz TanStack a samo
 * se po připojení neobnoví. Běží přímo v odběru, ne po vykreslení: co akce změní, je vidět už
 * v prvním vykreslení po připojení.
 */
export function useOnReconnect(action: () => void): void {
  useEffect(
    () =>
      onlineManager.subscribe((online) => {
        if (online) action();
      }),
    [action],
  );
}
