/**
 * Řádky dneška s kartami, které stojí pod svým tahem, ale záznam v rozhovoru nemají (#651): každá jde
 * za poslední řádek svého tahu, tedy pod jeho větu a karty, které už pod ní stojí. Karta, jejíž tah
 * mezi řádky není, sem nepatří: stojí podle času (`conversationRows`); kdyby přece přišla, jde na konec.
 * Karty jednoho tahu drží pořadí ze vstupu (určuje ho `useProposals`).
 */
export function placeUnderTurn<Row extends { readonly turnId: string | null }>(rows: readonly Row[], cards: readonly Row[]): readonly Row[] {
  const placed = [...rows];

  cards.forEach((card) => {
    const last = placed.findLastIndex((row) => row.turnId === card.turnId);
    placed.splice(last === -1 ? placed.length : last + 1, 0, card);
  });

  return placed;
}
