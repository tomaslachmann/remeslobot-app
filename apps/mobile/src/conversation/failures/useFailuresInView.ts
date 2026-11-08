import { useEffect, useRef } from 'react';

/**
 * Které neúspěchy (klíč a text) má obrazovka ukázat. `InfoStrip` se ohlásí, když se objeví, a Stack
 * rozhovor pod místností nechá připojený. Neúspěch, který vznikl pod místností a ještě nebyl vidět,
 * proto počká na návrat; ten, který už vidět byl, zůstane: proužek se neodpojí a neohlásí se znovu.
 */
export function useFailuresInView(failures: readonly (readonly [string, string])[], focused: boolean): ReadonlyMap<string, string> {
  const seen = useRef<ReadonlyMap<string, string>>(new Map());
  const inView = new Map(failures.filter(([key, failure]) => focused || seen.current.get(key) === failure));

  useEffect(() => {
    seen.current = inView;
  });

  return inView;
}
