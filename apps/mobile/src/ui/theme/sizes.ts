/**
 * Velikosti ovládání z návrhu: L 52 / M 44 / S 36, vždy plně zaoblené. Výška dotyku je L 52
 * (rozhodnutí manažera k #422; dřívějších 56 bylo z implementace #32). Hlavní akce jde
 * palcem jedné ruky a v rukavicích.
 */
export const controlSizes = {
  L: { height: 52, paddingHorizontal: 24, fontSize: 16 },
  M: { height: 44, paddingHorizontal: 20, fontSize: 15 },
  S: { height: 36, paddingHorizontal: 14, fontSize: 13 },
} as const;

export type ControlSize = keyof typeof controlSizes;

/** Nejmenší výška čehokoli, na co se ťuká v hlavní akci. */
export const touchTarget = controlSizes.L.height;

/** Ikonová tlačítka: mikrofon 52, zpět a zavřít 44. */
export const iconButtonSizes = { microphone: 52, back: 44, close: 44 } as const;

/** Pole v přihlášení a registraci a zaškrtávátko. */
export const fieldSizes = { height: 56, iconSize: 18, borderWidth: 1, focusedBorderWidth: 1.5 } as const;

export const checkboxSizes = { box: 26, borderWidth: 1.5, tick: 16 } as const;

/** Identita: koule Báry a avatary lidí 96 / 48 / 40 / 18. */
export const identitySizes = { large: 96, medium: 48, small: 40, tiny: 18 } as const;
