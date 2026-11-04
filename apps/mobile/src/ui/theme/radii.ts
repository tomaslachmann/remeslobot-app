/** Poloměry z návrhu. Tlačítka a pilulky jsou plně zaoblené (`pill`). */
export const radii = {
  /** Zaškrtávátko. */
  checkbox: 8,
  /** Dlaždice s datem v řádku dne, políčko kódu. */
  tile: 14,
  /** Dlaždice kategorie 40 v řádku seznamu. */
  smallTile: 12,
  /** Dlaždice části na domovské stránce Šuplíku. */
  drawerTile: 18,
  /**
   * Bubliny a plochy Šuplíku: tvoje bublina v rozhovoru s Bárou, bublina v místnosti (obrazovky
   * 9a, 17a–c, 30d, 7d, 7i, 7j), tichá varianta widgetu, skupina řádků Šuplíku, ceník, dohoda,
   * odnes si všechno, prázdný stav a sbalená kapitola.
   */
  panel: 20,
  /** Pole, proužek s informací, stopa. */
  field: 16,
  /** Ocásek bubliny: roh u mluvčího. */
  bubbleTail: 6,
  /** Skupina řádků v kartě (souhlasy 14a). */
  group: 22,
  /** Widget, karta a navrhovaná odpověď. */
  card: 24,
  /** Spodní list. */
  sheet: 28,
  pill: 999,
} as const;
