import type { ComponentType } from 'react';
import { DiscardedStep, type DiscardedStepProps } from './discarded/DiscardedStep';
import { TakenStep, type TakenStepProps } from './taken/TakenStep';

/** Co která podoba kroku potřebuje. */
type KindProps = { taken: TakenStepProps; discarded: DiscardedStepProps };

export type StepLogKindName = keyof KindProps;

/** Vlastnosti řádku deníku v podobě `state`: každá podoba chce svoje údaje. */
export type StepLogRowProps = { [Kind in StepLogKindName]: { readonly state: Kind } & KindProps[Kind] }[StepLogKindName];

/**
 * Registr podob kroku v deníku (obrazovka 11h, rozhodnutí manažera k #427): udělaný krok,
 * nebo zahozený. Nová podoba = nový modul a záznam tady.
 */
export const stepLogKinds: { readonly [Kind in StepLogKindName]: ComponentType<KindProps[Kind]> } = {
  taken: TakenStep,
  discarded: DiscardedStep,
};
