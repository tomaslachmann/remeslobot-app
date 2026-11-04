/**
 * Stíny z návrhu. Stín je barva s odsazením, proto bydlí u barev (barva natvrdo smí jen sem).
 * Tvar odpovídá `boxShadow` v React Native (objekt, platí na iOS i Androidu).
 */
export const shadows = {
  /** Jezdec vypnutého přepínače: `0 1px 3px rgba(0,0,0,.2)`. */
  thumb: { offsetX: 0, offsetY: 1, blurRadius: 3, color: 'rgba(0, 0, 0, 0.2)' },
  /** Navrhovaná odpověď (bublina čekající na ťuknutí): `0 2px 10px rgba(0,0,0,.06)`. */
  reply: { offsetX: 0, offsetY: 2, blurRadius: 10, color: 'rgba(0, 0, 0, 0.06)' },
  /** Karta widgetu v klidu: `0 6px 20px rgba(0,0,0,.07)`. */
  card: { offsetX: 0, offsetY: 6, blurRadius: 20, color: 'rgba(0, 0, 0, 0.07)' },
  /**
   * Záře widgetu při příchodu (návrh `brGlow`, vrchol animace): tenký teplý lem
   * `0 0 0 1.5px rgba(255,150,110,.45)` a růžová záře `0 18px 50px rgba(244,111,160,.22)`.
   */
  arrivalGlow: [
    { offsetX: 0, offsetY: 0, blurRadius: 0, spreadDistance: 1.5, color: 'rgba(255, 150, 110, 0.45)' },
    { offsetX: 0, offsetY: 18, blurRadius: 50, color: 'rgba(244, 111, 160, 0.22)' },
  ],
} as const;
