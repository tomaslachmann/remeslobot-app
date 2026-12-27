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

/**
 * Ikonová tlačítka: mikrofon a nahrávání 52 (ikona 22 a 20), zpět a zavřít 44 (ikona 16),
 * křížek zrušení hledání 52 (ikona 18, návrh 12a).
 * Šipka Odeslat: 56 vedle lišty při nahrávání (ikona 22) a 38 v poli, když píšeš (ikona 17).
 */
export const iconButtonSizes = {
  microphone: { size: 52, iconSize: 22 },
  recording: { size: 52, iconSize: 20, halo: 6 },
  back: { size: 44, iconSize: 16 },
  close: { size: 44, iconSize: 16 },
  cancelSearch: { size: 52, iconSize: 18 },
  send: { size: 56, iconSize: 22 },
  sendInline: { size: 38, iconSize: 17 },
  camera: { size: 38, iconSize: 21 },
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

/**
 * Koule Báry: velikosti identity a navíc podpis 14 v popisku nad bublinou v místnosti (9a, 17a),
 * koule 32 v pilulce Báry v hlavičce místnosti (17a), koule v liště 36 (návrh „Hledání přes
 * Báru“) a v hlasu Poslouchám 64 a Drž a mluv 76 („Hlas · nahrávání“). Avatar lidí je dál jen
 * ve velikostech identity.
 */
export const orbSizes = { ...identitySizes, signature: 14, pill: 32, bar: 36, listening: 64, holding: 76, thinking: 34 } as const;

/**
 * Lišta „Zeptej se Báry“ (návrh „Vstup a hlavička“, „Hlas · nahrávání“, 12a): pole 52, při
 * nahrávání 56 s obíhajícím rámečkem 2 (čtverec přechodu 420). Pole začíná
 * ikonou klávesnice 19 s odsazením 18, nebo koulí s odsazením 8; když píšeš, končí šipkou 7
 * od okraje. Vlnka má 16 sloupků 3 × 22 s mezerou 3, v tichu na 35 % výšky. Zámek nahrávání
 * 52 × 86 (zámek 18, šipka 14), mikrofon na kouli Drž a mluv 26 a koule přesahuje lištu
 * (−10 / −6 / −6). Prosvícení spodku je 300 vysoké a sahá 16 pod lištu.
 */
export const barSizes = {
  height: 52,
  voiceHeight: 56,
  frame: 2,
  frameRing: 420,
  keyboardPaddingStart: 18,
  orbPaddingStart: 8,
  paddingEnd: 16,
  typingPaddingEnd: 7,
  voicePaddingStart: 16,
  voicePaddingEnd: 8,
  gap: 10,
  voiceGap: 8,
  keyboardIconSize: 19,
  photoPreview: 44,
  wave: { count: 16, width: 3, height: 22, gap: 3, radius: 2, quiet: 0.35 },
  lock: { width: 52, height: 86, iconSize: 18, caretSize: 14, paddingTop: 12, paddingBottom: 8, inset: 6 },
  holdingMicSize: 26,
  holdingOverhang: { top: -10, end: -6, bottom: -6 },
  cancelCaretSize: 14,
  pulse: { lineWidth: 2, lineInset: -10 },
  orbGap: 14,
  glow: { height: 300, below: 16 },
} as const;

/**
 * Pilulka v hlavičce (návrh „Vstup a hlavička“, „Hlavička stránky“, 17a): výška 44, mezera 7.
 * Zpět s šipkou 16 (vlevo 12, vpravo 16), Šuplík s ikonou 18 (16 z obou stran), Bára v místnosti
 * s koulí 32 (vlevo 6, vpravo 14).
 */
export const headerPillSizes = {
  height: 44,
  gap: 7,
  back: { paddingStart: 12, paddingEnd: 16, iconSize: 16 },
  drawer: { paddingStart: 16, paddingEnd: 16, iconSize: 18 },
  bara: { paddingStart: 6, paddingEnd: 14 },
} as const;

/**
 * Hlavička detailu (návrh „Hlavička detailu“): dvě akce vedle sebe dělí šířku v poměru
 * 1 : 1.4 (`flex: 1` a `flex: 1.4`), nezávisle na délce popisku.
 */
export const detailHeaderSizes = { actionShares: [1, 1.4] } as const;

/**
 * Hlavička místnosti (17a): podklad v barvě člověka sahá 260 od horního okraje a vybledne do
 * bílé.
 */
export const roomHeaderSizes = { washHeight: 260 } as const;

/**
 * Spodní list (návrh „Spodní list · hlavička“): úchyt 40 × 5, odsazení 10 nahoře, 18 po
 * stranách a 16 dole (nad výřezem displeje), mezi úchytem, nadpisem a obsahem 14.
 */
export const sheetSizes = {
  handleWidth: 40,
  handleHeight: 5,
  handleRadius: 3,
  paddingTop: 10,
  paddingHorizontal: 18,
  paddingBottom: 16,
  gap: 14,
} as const;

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

/** Věta Báry po slovech: mezera mezi slovy, šířka mezery písma věty (`typography.sentence`). */
export const sentenceSizes = { wordGap: 6 } as const;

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

/**
 * Bloky kalendáře v rozhovoru (návrh 7f): sloupec času v dni 46, výška sloupce týdne 140
 * s pruhy odsazenými 3 a zaoblenými 9, kolečko dne v týdnu 30 a v měsíci 34, čtverec legendy
 * 12 se zaoblením 4, obrys návrhu 1,5. Kolečka jsou nejmenší velikost, s velkým písmem rostou.
 */
export const calendarSizes = {
  timeColumn: 46,
  weekColumnHeight: 140,
  weekBarInset: 3,
  weekBarRadius: 9,
  weekDayCircle: 30,
  monthDayCircle: 34,
  legendSwatch: 12,
  legendSwatchRadius: 4,
  proposalOutline: 1.5,
} as const;
