import type { AskBarKindName } from './kinds/askBarKinds';

/**
 * Živý přepis: co už Bára slyšela jistě a poslední slovo, kterým si ještě není jistá
 * (ukáže se průhledně). Rozdělení dodá přepis řeči (#282), komponenta text nedělí.
 */
export type Transcript = { readonly settled: string; readonly tentative: string };

/**
 * Co lišta „Zeptej se Báry“ dostává. Stav hlasu, přepis, hlasitost a čas nahrávání jsou vstup;
 * mikrofon, zvuk a přepis napojí #282. Lišta jen ukazuje a hlásí stisky.
 */
export type AskBarInput = {
  /** Kde lišta je: rozhovor („Napiš, nebo vyfoť…“), nebo hledání v Šuplíku s malou koulí. */
  kind: AskBarKindName;
  /** Napsaný text v poli. */
  text: string;
  onChangeText: (text: string) => void;
  /** Šipka Odeslat: napsaný text, nebo nahrávání (Poslouchám, Hlasitost). */
  onSend: () => void;
  /** Foťák v poli (návrh 29j); bez něj lišta fotku přidat neumí a foťák neukáže. */
  onCamera?: (() => void) | undefined;
  /** K liště je přiložená fotka: odeslat jde i bez textu. */
  attached?: boolean;
  /** Mikrofon v klidu: začni nahrávat. */
  onMicrophonePress: () => void;
  /** Zrušit nahrávání (křížek u Hlasitosti, „přetáhni a zruš“ u Drž a mluv). */
  onCancelRecording: () => void;
  /** Zamknout nahrávání, ať se dá mluvit bez držení (Drž a mluv). */
  onLockRecording: () => void;
  /** Živý přepis při nahrávání (Poslouchám). */
  transcript?: Transcript;
  /** Hlasitost 0–1 (Hlasitost): v tichu sloupky klesnou. */
  level?: number;
  /** Jak dlouho nahrávání trvá, v sekundách (Hlasitost). */
  elapsedSeconds?: number;
  /** Lišta nic nepřijme (pole, mikrofon i šipka jsou vypnuté). */
  disabled?: boolean;
};
