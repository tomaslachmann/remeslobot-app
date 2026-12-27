import type { AccessKind } from '@/access/AccessKind';
import type { paths } from '@remeslobot/contracts';
import type { ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

/** Přístup z API (#77): druh, stav, do kdy je klid po „Teď ne“ a komu patří (`member` telefonu, `company` firmě). */
export type AccessGrant = paths['/companies/{company}/access-grants']['get']['responses'][200]['content']['application/json']['grants'][number];

/**
 * Druh přístupu v Účtu (#1636): modul v registru `accessKinds` (sdílí ho Účet a karta nabídky v rozhovoru). Jádro oddílu se podle druhu nevětví, texty dodává
 * modul. `sees` a `hidden` říkají, co Bára u přístupu vidí a co ne (příběh 18), `without` co bez něj nejde
 * a co se vypnutím smazalo (příběh 22). `forgets` je věta do potvrzení před vypnutím: co se smaže nebo přestane.
 * Co druh maže, říká modul; server to ví jen jako značku `ForgetsData` (#1634) a aplikaci to neposílá.
 */
export type AccessKindModule = {
  /** Stálý název druhu z API (`calendar`). */
  readonly name: string;
  readonly title: string;
  /** Věty o parťákovi nesou jeho jméno a zájmeno v jeho rodě z API (#457). */
  readonly sees: ByAssistant;
  /** Jen u druhu, který z telefonu něco čte; oznámení nic nečtou, a tak ji nemají (zakladatel 27. 12. 2026). */
  readonly hidden?: string;
  readonly without: ByAssistant;
  readonly forgets: ByAssistant;
  /** Věta, když systém telefonu oprávnění nedal; druh bez ní má společnou (`proposalTexts.accessOffer.denied`). */
  readonly denied?: ByAssistant;
  /** Žádost o oprávnění systému telefonu pro kartu nabídky (#1635); druh bez ní („Povolit“ ho nenabídne) pole nemá. */
  readonly permission?: AccessKind;
};
