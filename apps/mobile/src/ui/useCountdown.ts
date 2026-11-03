import { useEffect, useState } from 'react';

/** Zbývající sekundy do nuly; `restart` začne odpočet znovu. */
export function useCountdown(initialSeconds: number): { remaining: number; restart: (seconds: number) => void } {
  const [deadline, setDeadline] = useState(() => Date.now() + Math.max(0, initialSeconds) * 1000);
  const [now, setNow] = useState(Date.now);
  const remaining = Math.max(0, Math.ceil((deadline - now) / 1000));

  useEffect(() => {
    if (remaining === 0) return undefined;
    const timer = setInterval(() => setNow(Date.now()), 1000);

    return () => clearInterval(timer);
  }, [remaining]);

  const restart = (seconds: number) => {
    setDeadline(Date.now() + Math.max(0, seconds) * 1000);
    setNow(Date.now());
  };

  return { remaining, restart };
}

export function formatSeconds(seconds: number): string {
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
