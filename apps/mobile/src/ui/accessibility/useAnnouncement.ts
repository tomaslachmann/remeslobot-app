import { useEffect } from 'react';
import { AccessibilityInfo } from 'react-native';

/**
 * Přečte zprávu čtečkou, jakmile se objeví nebo změní. VoiceOver nový text sám neohlásí
 * (`accessibilityRole="alert"` to na iOS neudělá) a `accessibilityLiveRegion` platí jen na
 * Androidu; oznámení funguje na obou a zazní jednou.
 */
export function useAnnouncement(message: string | null | undefined): void {
  useEffect(() => {
    if (message) AccessibilityInfo.announceForAccessibility(message);
  }, [message]);
}
