/** Průhlednost celého prvku: vypnuté ovládání bez vlastní barvy, kruh nahrávání, skrytý prvek. */
export const opacity = {
  disabled: 0.5,
  /** Poslední slovo přepisu, kterým si Bára ještě není jistá (návrh „Hlas · nahrávání“). */
  tentative: 0.35,
  /** Kruh kolem nahrávání (Žár na 20 %). */
  halo: 0.2,
  /** Ztlumená karta, která čeká na druhého a nic po tobě nechce (nabídka bez odpovědi, návrh 11c). */
  muted: 0.6,
  /** Prvek, který drží místo, ale není vidět (popisek tlačítka při „pracuju“). */
  hidden: 0,
  /**
   * Pole, které přijímá vstup, ale není vidět (kód z SMS kreslí políčka samo). Méně než 0.01
   * by iOS vyřadil z ťuknutí i z kurzoru čtečky.
   */
  inputOnly: 0.011,
} as const;
