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
 * Odpověď systému na „Omezit pohyb“, nebo `null`, dokud systém neodpověděl. Pro jednorázovou
 * animaci při objevení (příchod widgetu, vyjetí spodního listu), která má počkat na odpověď,
 * ne začít z klidu a pak poskočit.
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
