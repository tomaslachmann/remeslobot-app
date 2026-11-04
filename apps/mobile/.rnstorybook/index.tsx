import { LiteUI } from '@storybook/react-native-ui-lite';
import { LogBox } from 'react-native';
import { view } from './storybook.requires';

/**
 * Seznam příběhů v LiteUI kreslí `@legendapp/list` a ten při posunu hlásí výkonové varování
 * „No unused container available“ (jeho odhad výšky řádku nesedí). V aplikaci se nekreslí,
 * nastavit ho nejde a v simulátoru by vyskočilo jako „Open debugger to view warnings“ přes
 * každý příběh. Metro ho dál vypíše do logu, jen se neukáže v aplikaci.
 */
LogBox.ignoreLogs(['[legend-list] No unused container available']);

/**
 * Storybook jen ve vývojovém buildu: trasa `/storybook` (`src/app/storybook.tsx`). V produkci
 * tenhle soubor Metro nahradí stubem balíčku (`metro/storybook.ts`). Výběr příběhu se neukládá.
 */
const StorybookUIRoot = view.getStorybookUI({ CustomUIComponent: LiteUI, shouldPersistSelection: false });

export default StorybookUIRoot;
