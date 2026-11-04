import { useEffect } from 'react';
import { Animated } from 'react-native';

/**
 * Smyčka animace `once`, dokud `playing`; po zastavení vrátí hodnotu do klidu (0). Sdílí ji
 * koule Báry (otáčení, dýchání) i lišta při nahrávání (rámeček, kruh kolem koule).
 */
export function useLoop(value: Animated.Value, playing: boolean, once: (value: Animated.Value) => Animated.CompositeAnimation) {
  useEffect(() => {
    if (!playing) {
      value.setValue(0);
      return;
    }
    const loop = Animated.loop(once(value));
    loop.start();

    return () => loop.stop();
  }, [playing, value, once]);
}
