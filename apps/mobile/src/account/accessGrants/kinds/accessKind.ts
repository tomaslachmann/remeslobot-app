import type { paths } from '@remeslobot/contracts';

/** Přístup z API (#77): druh, stav, do kdy je klid po „Teď ne“ a komu patří (`member` telefonu, `company` firmě). */
export type AccessGrant = paths['/companies/{company}/access-grants']['get']['responses'][200]['content']['application/json']['grants'][number];

/**
 * Druh přístupu v Účtu (#1636): modul v registru `accessKinds`. Jádro oddílu se podle druhu nevětví, texty dodává
 * modul. `sees` a `hidden` říkají, co Bára u přístupu vidí a co ne (příběh 18), `without` co bez něj nejde
 * a co se vypnutím smazalo (příběh 22). `forgets` je věta do potvrzení před vypnutím: co se smaže.
 * Co druh maže, říká modul; server to ví jen jako značku `ForgetsData` (#1634) a aplikaci to neposílá.
 */
export type AccessKindModule = {
  /** Stálý název druhu z API (`calendar`). */
  readonly name: string;
  readonly title: string;
  readonly sees: string;
  readonly hidden: string;
  readonly without: string;
  readonly forgets: string;
};
