import { useEffect, useState } from 'react';

/** Karty rozhovoru: jestli už v seznamu je a jak k ní sjet. */
type CardLinks = { has: (proposalId: string) => boolean; open: (proposalId: string) => void };

/**
 * Sjede ke kartě, i když ji rozhovor ještě nemá (právě založená, #1628): ID si zapamatuje a otevře ji, až se
 * v seznamu objeví. Volat lze i po `await`, na vykreslení, ze kterého volání vyšlo, nezáleží.
 */
export function useOpenWhenShown({ has, open }: CardLinks): (proposalId: string) => void {
  const [wanted, setWanted] = useState<string | null>(null);

  useEffect(() => {
    if (wanted === null || !has(wanted)) return;
    setWanted(null);
    open(wanted);
  });

  return setWanted;
}
