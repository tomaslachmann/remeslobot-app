import type { paths } from '@remeslobot/contracts';

/** Přístup z API (#77): druh, stav, do kdy je klid po „Teď ne“ a komu patří (`member` telefonu, `company` firmě). */
export type AccessGrant = paths['/companies/{company}/access-grants']['get']['responses'][200]['content']['application/json']['grants'][number];

/** Co po ťuknutí na vypínač udělat dál: zapsat změnu na serveru, nebo už je vyřízeno (otevřelo se nastavení telefonu). */
export type Change = 'server' | 'handled';

/** Co modul druhu smí z telefonu: otevřít jeho nastavení. */
export type PhoneSettings = { readonly open: () => void };

/** Jak se druh přístupu změní ťuknutím na vypínač. */
export type Turn = (phone: PhoneSettings) => Change;

/**
 * Druh přístupu v Účtu (#1636): modul v registru `accessKinds`. Jádro oddílu se podle druhu nevětví, texty
 * i způsob změny dodává modul. `sees` a `hidden` říkají, co Bára u přístupu vidí a co ne (příběh 18), `without`
 * co bez něj nejde (příběh 22). `turnOn` je `null`, když zapnout z Účtu nejde (potřebuje dotaz na oprávnění
 * telefonu z karty nabídky).
 */
export type AccessKindModule = {
  /** Stálý název druhu z API (`calendar`). */
  readonly name: string;
  readonly title: string;
  readonly sees: string;
  readonly hidden: string;
  readonly without: string;
  readonly turnOn: Turn | null;
  readonly turnOff: Turn;
};

/** Změna se zapíše na serveru (odebrání smaže, co Bára přístupem dostala). */
export const onServer: Turn = () => 'server';

/** Oprávnění drží systém telefonu: Účet jen otevře nastavení a nic na serveru nemění. */
export const inPhoneSettings: Turn = (phone) => {
  phone.open();

  return 'handled';
};
