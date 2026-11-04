import { useEffect } from 'react';
import { Animated } from 'react-native';

/**
 * Smyčka animace `once`, dokud `playing`; po zastavení vrátí hodnotu do klidu (0). Sdílí ji
 * koule Báry (otáčení, dýchání) i lišta při nahrávání (rámeček, kruh kolem koule, sloupky
 * vlnky). `delay` posune začátek smyčky (jen poprvé), ať se sloupky vlnky nekývají spolu.
 */
export function useLoop(value: Animated.Value, playing: boolean, once: (value: Animated.Value) => Animated.CompositeAnimation, delay = 0) {
  useEffect(() => {
    if (!playing) {
      value.setValue(0);
      return;
    }
    const loop = Animated.loop(once(value));
    const animation = delay > 0 ? Animated.sequence([Animated.delay(delay), loop]) : loop;
    animation.start();

    return () => animation.stop();
  }, [playing, value, once, delay]);
}
