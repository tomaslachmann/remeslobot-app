import { onlineManager } from '@tanstack/react-query';
import { useSyncExternalStore } from 'react';
import { isOnline } from './onlineSignal';

const subscribe = (onChange: () => void) => onlineManager.subscribe(onChange);

/**
 * Je aplikace online? Stav drží `onlineManager`, kterému ho předává `AppQueryProvider`, takže lišta
 * i dotazy vidí vždy totéž.
 */
export function useOnline(): boolean {
  return useSyncExternalStore(subscribe, isOnline);
}
