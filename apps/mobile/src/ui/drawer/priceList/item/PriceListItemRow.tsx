import { stateSwitch } from '../../../kinds/stateSwitch';
import { priceItemKinds } from './priceItemKinds';

/**
 * Položka ceníku (návrh „Ceník a pravidlo“ a obrazovka 11f, `CONTEXT.md` Položka ceníku).
 * Podobu (s cenou, nebo bez ní) bere z registru `priceItemKinds`, sama se podle ní nevětví.
 */
export const PriceListItemRow = stateSwitch(priceItemKinds);
