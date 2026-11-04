import type { StateKinds, StateProps } from '../../kinds/stateSwitch';
import { DiscardedStep, type DiscardedStepProps } from './discarded/DiscardedStep';
import { TakenStep, type TakenStepProps } from './taken/TakenStep';

/** Co která podoba kroku potřebuje. */
type KindProps = { taken: TakenStepProps; discarded: DiscardedStepProps };

/** Vlastnosti řádku deníku v podobě `state`: každá podoba chce svoje údaje. */
export type StepLogRowProps = StateProps<KindProps>;

/**
 * Registr podob kroku v deníku (obrazovka 11h, rozhodnutí manažera k #427): udělaný krok,
 * nebo zahozený. Nová podoba = nový modul a záznam tady.
 */
export const stepLogKinds: StateKinds<KindProps> = {
  taken: TakenStep,
  discarded: DiscardedStep,
};
