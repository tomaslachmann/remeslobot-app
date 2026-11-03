/** Barvy a rozměry podle návrhu (`docs/design/bara`, obrazovky 14a). */
export const colors = {
  text: '#222222',
  muted: '#717171',
  surface: '#ffffff',
  subtle: '#f2f2f2',
  disabled: '#d6d6d6',
  border: '#c4c4c4',
  error: '#b3261e',
} as const;

/** Hlavní akce jde palcem i v rukavicích: aspoň 56 bodů na výšku. */
export const touch = { minHeight: 56, radius: 28 } as const;
