import type { Meta, StoryObj } from '@storybook/react-native';
import { idleQuestion } from '../search/ask/idleQuestion';
import { drawerSection } from '../sections/drawerSections';
import { DrawerSectionView } from './DrawerSectionScreen';
import { defaultAssistant, forAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Kostra přihrádky (návrh 11) nad moduly, které zatím nemají obsah, bez serveru a navigace: pilulka
 * zpět, název a prázdný stav hlasem Báry. Podle těchto příběhů zakladatel schvaluje věty prázdných
 * stavů (#879). Obsah, počet vedle názvu a přepínač pohledu přijdou s #288 až #295; přihrádka
 * s obsahem má příběhy u svého modulu (Zakázky: `sections/jobs/JobsSection.stories.tsx`).
 */
const noop = () => undefined;

const meta = {
  title: 'Obrazovky/Šuplík · přihrádka',
  component: DrawerSectionView,
  parameters: { layout: 'fullscreen' },
  args: { companyId: 'storybook', question: idleQuestion, onBack: noop },
} satisfies Meta<typeof DrawerSectionView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Příběh přihrádky `name` z registru; název příběhu je název přihrádky. */
function storyOf(name: string): Story {
  const section = drawerSection(name);
  if (section === null) throw new Error(`Přihrádka ${name} není v registru.`);

  return { name: forAssistant(section.title, defaultAssistant), args: { section } };
}

export const People = storyOf('people');
export const Documents = storyOf('documents');
export const Money = storyOf('money');
export const Days = storyOf('days');
export const Notebook = storyOf('notebook');
export const PriceList = storyOf('price_list');
export const Agreements = storyOf('agreements');
export const StepLog = storyOf('step_log');
