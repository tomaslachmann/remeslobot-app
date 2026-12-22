import type { ButtonVariantName } from '@/ui/controls/button/buttonVariants';
import type { IconName } from '@/ui/icon/icons';
import type { ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Rozhodnutí o termínu, který čeká na řemeslníka: možnost karty žádosti o termín (`answer_options`), kterou tlačítko
 * odešle, a jak tlačítko vypadá. Možnost, kterou karta nenabízí, tlačítko v detailu nemá.
 */
export type AppointmentDecision = {
  readonly option: string;
  readonly label: string;
  /** Co tlačítko udělá, pro čtečku; věta o parťákovi nese jeho jméno z API (#457). */
  readonly hint: string | ByAssistant;
  readonly icon: IconName;
  readonly variant: ButtonVariantName;
  /**
   * Rozhodnutí termín samo nezmění a pokračuje v rozhovoru: detail po odeslání místo tlačítek ukáže tuhle větu.
   * `null`, když se výsledek ukáže v termínu; detail na něj pak počká.
   */
  readonly handedOver: string | ByAssistant | null;
  /** Odpověď odešla nebo mohla odejít, ale v detailu není vidět, jak dopadla. */
  readonly unseen: string;
  /** Kartu mezitím vyřídila jiná odpověď nebo ji stáhl přesun termínu: tohle rozhodnutí neprošlo. */
  readonly rejected: string;
};
