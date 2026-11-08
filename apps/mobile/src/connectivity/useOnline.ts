import { onlineManager } from '@tanstack/react-query';
import { useSyncExternalStore } from 'react';

const subscribe = (onChange: () => void) => onlineManager.subscribe(onChange);
const isOnline = () => onlineManager.isOnline();

/**
 * Je aplikace online? Stav drží `onlineManager`, kterému ho předává `AppQueryProvider`, takže lišta
 * i dotazy vidí vždy totéž.
 */
export function useOnline(): boolean {
  return useSyncExternalStore(subscribe, isOnline);
}
