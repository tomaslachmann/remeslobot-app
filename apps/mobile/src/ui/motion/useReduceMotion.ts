import { useEffect, useState } from 'react';
import { AccessibilityInfo } from 'react-native';

/**
 * Zapnuté „Omezit pohyb“ v systému (iOS Zpřístupnění, Android „Odstranit animace“). Dokud
 * systém neodpoví, platí, že je zapnuté: nic se nerozhýbe dřív, než víme, že smí.
 * https://reactnative.dev/docs/accessibilityinfo
 */
export function useReduceMotion(): boolean {
  return useReduceMotionAnswer() ?? true;
}

/**
 * „Omezit pohyb“, jak ho systém řekl; `null`, dokud neodpověděl. Pro pohyb, který se hraje
 * jen jednou při objevení (spodní list), a proto musí počkat na odpověď.
 */
export function useReduceMotionAnswer(): boolean | null {
  const [reduceMotion, setReduceMotion] = useState<boolean | null>(null);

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
