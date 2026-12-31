import type { components } from '@remeslobot/contracts';
import type { ComponentType } from 'react';
import type { ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { autonomyPart } from './parts/autonomy/autonomyPart';
import { fixedBoundariesPart } from './parts/fixedBoundaries/fixedBoundariesPart';
import { learnedPart } from './parts/learned/learnedPart';
import { rulesPart } from './parts/rules/rulesPart';
import { waitingPart } from './parts/waiting/waitingPart';

/** Dohody firmy z `GET …/drawer/agreements` (`DrawerAgreementsResource`). */
export type DrawerAgreements = components['schemas']['DrawerAgreementsResource'];

/** Co oddíl dostane: dohody, „Změnit“ (otevře rozhovor s Bárou), odškrtnutí dohody (`onEnd`, zeptá se na její zrušení) a kdy se přihrádka otevřela. */
export type AgreementsPartProps = {
  readonly agreements: DrawerAgreements;
  readonly onChange: () => void;
  readonly onEnd: (versionId: string) => void;
  readonly now: Date;
};

/**
 * Jeden oddíl přihrádky Dohody (#295): nadpis a obsah, který si oddíl z dohod složí sám, i svůj prázdný stav.
 * `shown`: oddíl se ukáže, jen když platí („Čeká na tvoje ano“, jen když něco čeká); bez něj vždy.
 */
export type AgreementsPart = {
  /** Stálé jméno oddílu; klíč v seznamu, ať se oddíl nepřipojuje znovu, když jiný zmizí. */
  readonly name: string;
  /** Nadpis oddílu; u oddílů o parťákovi podle jeho jména a rodu (#457). */
  readonly title: string | ByAssistant;
  readonly shown?: (agreements: DrawerAgreements) => boolean;
  readonly Body: ComponentType<AgreementsPartProps>;
};

/**
 * Registr oddílů v pevném pořadí z návrhu 33: co smí Bára sama, pravidla, co se naučila, co čeká na ano
 * a pevné hranice. Nový oddíl = nový modul ve vlastní podsložce a řádek tady; obsah se podle oddílu nevětví.
 */
export const agreementsParts: readonly AgreementsPart[] = [autonomyPart, rulesPart, learnedPart, waitingPart, fixedBoundariesPart];
