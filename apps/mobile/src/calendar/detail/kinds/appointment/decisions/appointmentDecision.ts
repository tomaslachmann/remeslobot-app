import type { ButtonVariantName } from '@/ui/controls/button/buttonVariants';
import type { IconName } from '@/ui/icon/icons';

/**
 * Rozhodnutí o termínu, který čeká na řemeslníka: možnost karty žádosti o termín (`answer_options`), kterou tlačítko
 * odešle, a jak tlačítko vypadá. Možnost, kterou karta nenabízí, tlačítko v detailu nemá.
 */
export type AppointmentDecision = {
  readonly option: string;
  readonly label: string;
  readonly hint: string;
  readonly icon: IconName;
  readonly variant: ButtonVariantName;
  /**
   * Rozhodnutí termín samo nezmění a pokračuje v rozhovoru: detail se po odeslání zavře a čtečka řekne tuhle větu.
   * `null`, když se výsledek ukáže v termínu; detail pak zůstane otevřený a počká na něj.
   */
  readonly handedOver: string | null;
  /** Odpověď odešla nebo mohla odejít, ale v detailu není vidět, jak dopadla. */
  readonly unseen: string;
  /** Kartu mezitím vyřídila jiná odpověď nebo ji stáhl přesun termínu: tohle rozhodnutí neprošlo. */
  readonly rejected: string;
};
