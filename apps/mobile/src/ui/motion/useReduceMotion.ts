import { useEffect, useState } from 'react';
import { AccessibilityInfo } from 'react-native';

/**
 * Zapnuté „Omezit pohyb“ v systému (iOS Zpřístupnění, Android „Odstranit animace“). Dokud
 * systém neodpoví, platí, že je zapnuté: nic se nerozhýbe dřív, než víme, že smí.
 * https://reactnative.dev/docs/accessibilityinfo
 */
export function useReduceMotion(): boolean {
  const [reduceMotion, setReduceMotion] = useState(true);

  useEffect(() => {
    let active = true;
    AccessibilityInfo.isReduceMotionEnabled().then((enabled) => active && setReduceMotion(enabled));
    const subscription = AccessibilityInfo.addEventListener('reduceMotionChanged', setReduceMotion);

    return () => {
      active = false;
      subscription.remove();
    };
  }, []);

  return reduceMotion;
}
