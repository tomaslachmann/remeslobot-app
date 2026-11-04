import { typography } from './typography';

/**
 * Velikosti tlačítek z návrhu: L 52 / M 44 / S 36, vždy plně zaoblené. Písmo popisku je role
 * z `typography` (jediný zdroj velikosti písma) a ikona vlevo od popisku má velikost podle
 * návrhu (L 18, M 17; S návrh nekreslí, 15 drží poměr k písmu 13).
 */
export const controlSizes = {
  L: { height: 52, paddingHorizontal: 24, label: typography.control, iconSize: 18 },
  M: { height: 44, paddingHorizontal: 20, label: typography.calloutStrong, iconSize: 17 },
  S: { height: 36, paddingHorizontal: 14, label: typography.controlSmall, iconSize: 15 },
} as const;

export type ControlSize = keyof typeof controlSizes;

/**
 * Výška dotyku hlavní akce je L 52 (rozhodnutí manažera k #422). Hlavní akce jde palcem
 * jedné ruky a v rukavicích.
 */
export const touchTarget = controlSizes.L.height;

/**
 * Nejmenší cíl dotyku čehokoli (44 b, Apple HIG). Menší prvek (tlačítko S 36) dostane
 * zvětšenou plochu dotyku (`hitSlop`), aby ho palec trefil, i když je kreslený menší.
 */
export const minimumTouchTarget = 44;

/** Ikonová tlačítka: mikrofon a nahrávání 52 (ikona 22 a 20), zpět a zavřít 44 (ikona 16). */
export const iconButtonSizes = {
  microphone: { size: 52, iconSize: 22 },
  recording: { size: 52, iconSize: 20, halo: 6 },
  back: { size: 44, iconSize: 16 },
  close: { size: 44, iconSize: 16 },
} as const;

/** Pole v přihlášení a registraci: 56, ikona 19, chyba pod polem s ikonou 15. */
export const fieldSizes = { height: 56, iconSize: 19, errorIconSize: 15, borderWidth: 1, focusedBorderWidth: 1.5 } as const;

/** Kód z SMS: políčko 44 × 56 na číslici, aktivní políčko má okraj 2. */
export const codeSizes = { width: 44, height: 56, borderWidth: 1.5, activeBorderWidth: 2 } as const;

/** Zaškrtávátko 26 s fajfkou 15. */
export const checkboxSizes = { box: 26, borderWidth: 1.5, iconSize: 15 } as const;

/** Čip: výška 46, ikona 17, vlevo 12 a vpravo 16. Segment: 44, mezi volbami 8. */
export const choiceSizes = { chipHeight: 46, chipIconSize: 17, chipPaddingStart: 12, chipPaddingEnd: 16, segmentHeight: 44 } as const;

/** Přepínač 51 × 31: dráha s odsazením 2 a jezdec 27. */
export const switchSizes = { width: 51, height: 31, padding: 2, thumb: 27 } as const;

/** Okraj outline tlačítka a čipu: v klidu 1, outline při stisku 2. */
export const outlineWidths = { idle: 1, pressed: 2 } as const;

/** Identita: koule Báry a avatary lidí 96 / 48 / 40 / 18. */
export const identitySizes = { large: 96, medium: 48, small: 40, tiny: 18 } as const;

/** Koule Báry: velikosti identity a navíc podpis 14 v popisku nad bublinou v místnosti (9a, 17a). */
export const orbSizes = { ...identitySizes, signature: 14 } as const;

/** Odznak: výška 26, okraj 10, mezera mezi ikonou a slovem 5, ikona 13. */
export const badgeSizes = { height: 26, paddingHorizontal: 10, gap: 5, iconSize: 13 } as const;

/** Proužek s informací: ikona 17. */
export const stripSizes = { iconSize: 17 } as const;

/** Průběh: tenký 4 se zaoblenou hotovou částí, dělený 10 s mezerou 2 mezi hotovou částí a zbytkem. */
export const progressSizes = {
  line: { height: 4, gap: 0, valueRadius: 2 },
  split: { height: 10, gap: 2, valueRadius: 0 },
} as const;

/**
 * Bubliny (návrh „Odpovědi a bubliny“): navrhovaná odpověď vysoká aspoň 48 s okrajem 18 a ikonou
 * 17; tvoje bublina 10 × 16, bublina v místnosti 10 × 14 (obrazovky 9a, 17a–c, 30d, 7d, 7i, 7j);
 * ikona u „hlasem“ a u kanálu 12. Tvoje zpráva Báře je široká nejvýš 85 % řádku, bublina
 * v místnosti 84 % (`maxWidth`).
 */
export const bubbleSizes = {
  reply: { minHeight: 48, paddingHorizontal: 18, iconSize: 17 },
  conversation: { paddingVertical: 10, paddingHorizontal: 16 },
  room: { paddingVertical: 10, paddingHorizontal: 14 },
  noteIconSize: 12,
  maxWidth: { conversation: '85%', room: '84%' },
} as const;

/** Widget (návrh „Widget“): ikona hlavičky 17, ikona stopy 20, okraj karty 1. */
export const widgetSizes = { headerIconSize: 17, traceIconSize: 20, borderWidth: 1 } as const;

/**
 * Prvky Šuplíku (návrh „Komponenty · náš bootstrap“, Dlaždice kategorie až Řádek seznamu,
 * a obrazovky Šuplíku 11d až 11i). Dlaždice části má linkovou ikonu 22 jako všech 27
 * nakreslených dlaždic (rozhodnutí manažera k #427), odsazení 11 / 11 / 10, mezi názvem
 * a počtem 1 a tečku 8; dlaždice dne 48 × 52; dlaždice kategorie 40 s ikonou 19; čas
 * v deníku má šířku aspoň 38 (11h); prázdný stav má svislé odsazení 22.
 */
export const drawerSizes = {
  drawerTile: { minHeight: 92, iconSize: 22, marker: 8, markerInset: 10, paddingTop: 11, paddingHorizontal: 11, paddingBottom: 10, textGap: 1 },
  dayTile: { width: 48, height: 52 },
  categoryTile: { size: 40, iconSize: 19 },
  chevronSize: 16,
  stepIconSize: 20,
  logIconSize: 17,
  logTimeWidth: 38,
  exportIconSize: 24,
  emptyPaddingVertical: 22,
} as const;
