import { usePreventRemove } from 'expo-router';
import { useState } from 'react';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';

/** Otázka před odchodem, který by zahodil neuložený podpis nebo výhradu. */
export type UnsavedSignature = {
  /** Odchod čeká na odpověď. */
  readonly asking: boolean;
  /** Zůstat na protokolu; podpis i výhrada zůstanou, jak jsou. */
  readonly stay: () => void;
  /** Odejít a neuložené zahodit. */
  readonly leave: () => void;
};

/**
 * Dokud je na obrazovce něco neuloženého (`unsaved`), odchod (pilulka i systémové Zpět na Androidu) se zastaví a čeká
 * na odpověď. Uloží-li se podpis, zatímco otázka svítí, otázka zmizí: není co ztratit.
 */
export function useUnsavedSignature(unsaved: boolean): UnsavedSignature {
  const once = useLeaveOnce();
  const [blocked, setBlocked] = useState<{ readonly repeat: () => void } | null>(null);
  const [leaving, setLeaving] = useState(false);
  usePreventRemove(unsaved && !leaving, ({ repeat }) => setBlocked({ repeat }));

  return {
    asking: unsaved && blocked !== null,
    stay: () => setBlocked(null),
    leave: once(() => {
      setBlocked(null);
      setLeaving(true);
      blocked?.repeat();
    }),
  };
}
