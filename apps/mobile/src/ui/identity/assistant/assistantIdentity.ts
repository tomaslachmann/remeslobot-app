import { createContext, useContext } from 'react';
import { gendered, inGender, type ByGender } from '@/text/byGender';

/**
 * Parťák firmy, jak ho texty aplikace potřebují (#457): jméno, rod a tvary jména. Tvary jsou data ze
 * serveru (`assistant` v `/me`), aplikace nic neskloňuje ani neodvozuje rod ze jména (ADR 0041).
 */
export type Assistant = {
  readonly name: string;
  readonly gender: string;
  readonly forms: {
    readonly genitive: string;
    readonly dative: string;
    readonly accusative: string;
    readonly instrumental: string;
    readonly possessive_plural: string;
  };
};

/**
 * Výchozí parťák, dokud aplikace firmu nezná (před přihlášením, ukázky komponent): stejná data jako
 * výchozí dvojice serveru (`AssistantPair::DEFAULT`). Jediné místo, kde je výchozí jméno v mobilu.
 */
export const defaultAssistant: Assistant = {
  name: 'Bára',
  gender: 'female',
  forms: { genitive: 'Báry', dative: 'Báře', accusative: 'Báru', instrumental: 'Bárou', possessive_plural: 'Bářiny' },
};

/** Parťák pro všechno pod sebou; hodnotu dodává `SessionAssistant` z přihlášení. */
export const AssistantContext = createContext<Assistant>(defaultAssistant);

/** Jediný zdroj jména, rodu a tvarů parťáka pro obrazovky i prvky (#457). */
export const useAssistant = (): Assistant => useContext(AssistantContext);

/** Slova v rodě parťáka („přemýšlela“ / „přemýšlel“); rod, který aplikace nezná, mluví tvarem `unknown`. */
export const inAssistantGender = <T>(words: ByGender<T>, assistant: Assistant): T => inGender(words, assistant.gender);

/** Znění, které závisí na parťákovi: jeho jméno v pádě z API nebo sloveso v jeho rodě. */
export type ByAssistant<T = string> = (assistant: Assistant) => T;

/** Ženské a mužské znění téže věty o parťákovi („udělala sama“ / „udělal sám“); vybírá rod z API, nic se neodvozuje. */
export const assistantSays =
  (female: string, male: string): ByAssistant =>
  (assistant) =>
    inAssistantGender(gendered(female, male), assistant);

/** Zájmeno parťáka ve 3. pádě v jeho rodě („řekl jsi jí“ / „řekl jsi mu“). */
export const toAssistant = assistantSays('jí', 'mu');

/** „sama“ / „sám“ o parťákovi v jeho rodě. */
export const assistantAlone = assistantSays('sama', 'sám');

/** Text, který na parťákovi nezávisí, nebo znění podle něj: obojí jako hotový text pro parťáka `assistant`. */
export const forAssistant = (text: string | ByAssistant, assistant: Assistant): string => (typeof text === 'string' ? text : text(assistant));
