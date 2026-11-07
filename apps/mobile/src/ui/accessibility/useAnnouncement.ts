import { useEffect } from 'react';
import { AccessibilityInfo } from 'react-native';

/** Přečte zprávu čtečkou hned teď (VoiceOver i TalkBack). */
export function announce(message: string): void {
  AccessibilityInfo.announceForAccessibility(message);
}

/**
 * Přečte zprávu až za tím, co čtečka právě říká. Volba `queue` je jen na iOS; na Androidu RN volá
 * obyčejné ohlášení.
 */
export function announceAfterSpeech(message: string): void {
  AccessibilityInfo.announceForAccessibilityWithOptions(message, { queue: true });
}

/**
 * Přečte zprávu čtečkou, jakmile se objeví nebo změní. VoiceOver nový text sám neohlásí
 * (`accessibilityRole="alert"` to na iOS neudělá) a `accessibilityLiveRegion` platí jen na
 * Androidu; oznámení funguje na obou a zazní jednou.
 */
export function useAnnouncement(message: string | null | undefined): void {
  useEffect(() => {
    if (message) announce(message);
  }, [message]);
}
