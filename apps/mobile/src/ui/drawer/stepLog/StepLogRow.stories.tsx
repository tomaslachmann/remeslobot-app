import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '@/ui/stories/StorySection';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { StepLogRow } from './StepLogRow';

const noop = () => undefined;

const meta = {
  title: 'Šuplík/Řádek deníku',
} satisfies Meta;

export default meta;

type Story = StoryObj;

/**
 * Jako na obrazovce 11h: kroky s původem a ikonou vpravo, zahozený krok přeškrtnutý Šedou
 * a „Vrátit“ (návrh „Řádek deníku“) jen u e-mailu, který ještě nedošel k zákazníkovi.
 */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Řádek deníku" layout="column">
      <RowGroup>
        <StepLogRow state="taken" time="15:07" icon="email" step="Odeslala nabídku Horákové" origin="schválil jsi ty" onOpen={noop} onUndo={noop} />
        <StepLogRow state="taken" time="9:41" icon="phoneIncoming" step="Vzala hovor od Horákové" origin="představila se jako AI · 1:12" onOpen={noop} />
        <StepLogRow state="discarded" time="7:20" step="Návrh slevy pro Dvořáka" reason="nesedí s pravidly" onOpen={noop} />
        <StepLogRow state="taken" time="7:15" icon="calendar" step="Navrhla Kučerové út 9:00" origin="podle tvé odpovědi" onOpen={noop} />
      </RowGroup>
    </StorySection>
  ),
};

/** Dlouhý název kroku s druhem přístupu; při největším písmu (AX5) jde čas nad název a ten se láme po slovech, ne po písmenech. */
export const LongTitle: Story = {
  name: 'Dlouhý název',
  render: () => (
    <StorySection title="Řádek deníku" layout="column">
      <RowGroup>
        <StepLogRow state="taken" time="14:38" icon="lock" step="Vypnutí přístupu · Přesměrování hovorů" origin="udělala sama" onOpen={noop} />
        <StepLogRow state="taken" time="14:37" icon="lock" step="Vypnutí přístupu · Oznámení" origin="udělala sama" onOpen={noop} />
      </RowGroup>
    </StorySection>
  ),
};
