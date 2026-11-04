import { stateSwitch } from '../../kinds/stateSwitch';
import { stepLogKinds } from './stepLogKinds';

/**
 * Řádek deníku (návrh „Řádek deníku“ a obrazovka 11h, `CONTEXT.md` Deník): čas, krok, odkud
 * je a ikona. Podobu (udělaný, nebo zahozený krok) bere z registru `stepLogKinds`, sám se
 * podle ní nevětví.
 */
export const StepLogRow = stateSwitch(stepLogKinds);
