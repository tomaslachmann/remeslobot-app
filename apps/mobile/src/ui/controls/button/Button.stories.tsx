import type { Meta, StoryObj } from '@storybook/react-native';
import { controlSizes, type ControlSize } from '@/ui/theme';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { Button } from './Button';

const meta = { title: 'Ovládání/Tlačítko', component: Button, args: { label: 'Pošli za mě', onPress: () => undefined } } satisfies Meta<
  typeof Button
>;

export default meta;

type Story = StoryObj<typeof meta>;

const noop = () => undefined;
const sizes = Object.keys(controlSizes) as ControlSize[];

/**
 * Všechny typy jako v návrhu „Tlačítka“: klid, stisk, „pracuju“ a vypnuté.
 * Šířka je podle obsahu.
 */
export const Variants: Story = {
  name: 'Typy',
  render: () => (
    <StoryPage>
      <StorySection title="Primary · klid / stisk / pracuju / vypnuté">
        <Button label="Pošli za mě" onPress={noop} />
        <Button label="Pošli za mě" testOnly_pressed onPress={noop} />
        <Button label="Pošli za mě" busy onPress={noop} />
        <Button label="Pošli za mě" disabled onPress={noop} />
      </StorySection>
      <StorySection title="Secondary · klid / stisk / pracuju / vypnuté">
        <Button label="Navigovat" icon="navigate" variant="secondary" onPress={noop} />
        <Button label="Navigovat" icon="navigate" variant="secondary" testOnly_pressed onPress={noop} />
        <Button label="Navigovat" icon="navigate" variant="secondary" busy onPress={noop} />
        <Button label="Navigovat" icon="navigate" variant="secondary" disabled onPress={noop} />
      </StorySection>
      <StorySection title="Outline · klid / stisk / pracuju / vypnuté">
        <Button label="Připojit" variant="outline" onPress={noop} />
        <Button label="Připojit" variant="outline" testOnly_pressed onPress={noop} />
        <Button label="Připojit" variant="outline" busy onPress={noop} />
        <Button label="Připojit" variant="outline" disabled onPress={noop} />
      </StorySection>
      <StorySection title="Link · únik, odklad, nevratná akce, vypnutý">
        <Button label="Teď ne" variant="link" onPress={noop} />
        <Button label="Otevřít celý šuplík" variant="link" onPress={noop} />
        <Button label="Smazat účet" variant="irreversibleLink" onPress={noop} />
        <Button label="Teď ne" variant="link" disabled onPress={noop} />
      </StorySection>
    </StoryPage>
  ),
};

/** Velikosti L 52 / M 44 / S 36 pro primary, secondary s ikonou a outline. */
export const Sizes: Story = {
  name: 'Velikosti',
  render: () => (
    <StoryPage>
      <StorySection title="Velikosti · L 52 / M 44 / S 36">
        {sizes.map((size) => (
          <Button key={size} label="Vystavit" size={size} onPress={noop} />
        ))}
      </StorySection>
      <StorySection title="Secondary s ikonou">
        {sizes.map((size) => (
          <Button key={size} label="Stáhnout" icon="download" variant="secondary" size={size} onPress={noop} />
        ))}
      </StorySection>
      <StorySection title="Outline">
        {sizes.map((size) => (
          <Button key={size} label="Připojit" variant="outline" size={size} onPress={noop} />
        ))}
      </StorySection>
    </StoryPage>
  ),
};

/**
 * Akce dole na obrazovce (uvítání 14a): tady je tlačítko přes celou šířku. Apple a Google
 * mají vlastní tlačítka podle pravidel značky (příběh „Přihlášení / Poskytovatelé“).
 */
export const ScreenActions: Story = {
  name: 'Akce obrazovky',
  render: () => (
    <StorySection title="Akce dole · přes celou šířku" layout="column">
      <Button label="Začít s telefonem" onPress={noop} />
      <Button label="Připojit kalendář" variant="outline" onPress={noop} />
      <Button label="Už mám účet" variant="link" onPress={noop} />
    </StorySection>
  ),
};

/** Jedno tlačítko s ovládáním v panelu Storybooku. */
export const Playground: Story = { name: 'Hřiště', args: { variant: 'primary', size: 'L' } };
