/** Kus rozhovoru a čas, kdy vznikl. Záznam může na obrazovce dát víc řádků, nebo žádný. */
export type Timed<Row> = { readonly createdAt: string; readonly rows: readonly Row[] };

/** Časy se porovnávají hodnotou, formáty a posuny se liší. Bez čitelného času je věc nejstarší: nová zpráva zůstane pod ní. */
const timeOf = (createdAt: string) => {
  const time = Date.parse(createdAt);

  return Number.isNaN(time) ? 0 : time;
};

/**
 * Řádky záznamů v jejich pořadí s volnými kusy mezi nimi: volný kus jde před první novější záznam,
 * za všechny, když žádný novější není. Pořadí záznamů se nemění, na obrazovce nemusí jít podle času
 * (karta pod větou svého tahu), takže se hledá první novější, ne poslední starší: odpověď uložená až
 * po kusu zůstane pod ním. Co je starší než první záznam, stojí před ním. Stejný čas dá stejné místo a volné kusy drží pořadí ze vstupu (určuje ho `useProposals`).
 */
export function placeByTime<Row>(entries: readonly Timed<Row>[], loose: readonly Timed<Row>[]): readonly Row[] {
  const placed = entries.map((entry) => ({ ...entry, time: timeOf(entry.createdAt) }));

  loose
    .map((piece) => ({ ...piece, time: timeOf(piece.createdAt) }))
    .sort((a, b) => a.time - b.time)
    .forEach((piece) => {
      const newer = placed.findIndex(({ time }) => time > piece.time);
      placed.splice(newer === -1 ? placed.length : newer, 0, piece);
    });

  return placed.flatMap(({ rows }) => rows);
}
