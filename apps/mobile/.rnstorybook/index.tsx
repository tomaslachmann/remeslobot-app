import { LiteUI } from '@storybook/react-native-ui-lite';
import { view } from './storybook.requires';

/**
 * Storybook jen ve vývojovém buildu: trasa `/storybook` (`src/app/storybook.tsx`). V produkci
 * tenhle soubor Metro nahradí stubem balíčku (`metro/storybook.ts`). Výběr příběhu se neukládá.
 */
const StorybookUIRoot = view.getStorybookUI({ CustomUIComponent: LiteUI, shouldPersistSelection: false });

export default StorybookUIRoot;
