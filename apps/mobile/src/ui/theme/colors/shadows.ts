/**
 * Stíny z návrhu. Stín je barva s odsazením, proto bydlí u barev (barva natvrdo smí jen sem).
 * Tvar odpovídá `boxShadow` v React Native (objekt, platí na iOS i Androidu).
 */
export const shadows = {
  /** Jezdec vypnutého přepínače: `0 1px 3px rgba(0,0,0,.2)`. */
  thumb: { offsetX: 0, offsetY: 1, blurRadius: 3, color: 'rgba(0, 0, 0, 0.2)' },
  /** Spodní list nad rozhovorem: `0 -6px 24px rgba(0,0,0,.1)`. */
  sheet: { offsetX: 0, offsetY: -6, blurRadius: 24, color: 'rgba(0, 0, 0, 0.1)' },
  /** Zámek nahrávání: `0 4px 14px rgba(0,0,0,.08)`. */
  lock: { offsetX: 0, offsetY: 4, blurRadius: 14, color: 'rgba(0, 0, 0, 0.08)' },
} as const;
