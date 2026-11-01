// Krystalizace (ADR 0037): z proudu částečných přepisů řeči vzniká blok se sloty.
// Čistý TypeScript bez I/O, běží v telefonu (React Native) i v Node gateway.
//
// Rozhraní je záměrně malé: `zacni(kontext)` a `stabilize(stav, vstup)`. Parser čísel,
// fuzzy shoda a skládání slotů jsou vnitřek modulu.

export { zacni, stabilize } from './stabilizator.js';
export type { Stav, Pamet } from './stabilizator.js';
export type {
  Blok,
  Celkem,
  Cena,
  Clovek,
  Co,
  DruhTerminu,
  Jednotka,
  JednotkaCeniku,
  Kontext,
  Mnozstvi,
  Oprava,
  Otazka,
  PolozkaCeniku,
  Radek,
  Slot,
  SlotId,
  Veta,
  Vstup,
} from './typy.js';
