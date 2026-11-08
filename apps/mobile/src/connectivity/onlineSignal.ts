import { onlineManager } from '@tanstack/react-query';

/** Je aplikace podle telefonu online? Stejný stav vidí lišta i dotazy (`AppQueryProvider`). */
export const isOnline = (): boolean => onlineManager.isOnline();

/** Počká na signál nejvýš `withinMs`; `true`, když je aplikace online, `false`, když čas vypršel. */
export function untilOnline(withinMs: number): Promise<boolean> {
  if (isOnline()) return Promise.resolve(true);

  return new Promise((resolve) => {
    const finish = (online: boolean) => {
      clearTimeout(timer);
      unsubscribe();
      resolve(online);
    };
    const timer = setTimeout(() => finish(false), withinMs);
    const unsubscribe = onlineManager.subscribe((online) => {
      if (online) finish(true);
    });
  });
}
