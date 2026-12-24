import { act } from 'react';
import { vi } from 'vitest';

/** Posune falešný čas o `ms` a nechá React překreslit. */
export const advance = (ms: number) => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));

/**
 * Čeká pod falešnými časovači, dokud neplatí `check`, a mezi pokusy posouvá čas po `stepMs`. Na tom, kolik kol
 * potřebuje přečtení odpovědi, tak test nezávisí.
 */
export const until = (check: () => void, stepMs = 0) =>
  vi.waitFor(
    async () => {
      await advance(stepMs);
      check();
    },
    { interval: 1, timeout: 5000 },
  );
