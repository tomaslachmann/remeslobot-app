import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { SignaturePad } from './SignaturePad';
import { sampleSignature } from './signatureFixtures';
import { emptySignature } from './strokes';

/** Plocha pro podpis prstem (#280): prázdná, podepsaná a vypnutá během ukládání. V příběhu „Zkusit“ jde kreslit. */
const texts = { placeholder: 'Tady se zákazník podepíše prstem', accessibilityLabel: 'Podpis zákazníka', valueText: { empty: 'Zatím bez podpisu', signed: 'Podepsáno' } };

const noop = () => undefined;

const meta = {
  title: 'Ovládání/Plocha podpisu',
  component: SignaturePad,
  args: { signature: emptySignature, onChange: noop, ...texts },
} satisfies Meta<typeof SignaturePad>;

export default meta;

type Story = StoryObj<typeof meta>;

function Drawable() {
  const [signature, setSignature] = useState(emptySignature);

  return <SignaturePad signature={signature} onChange={setSignature} {...texts} />;
}

export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Prázdná" layout="column">
        <SignaturePad signature={emptySignature} onChange={noop} {...texts} />
      </StorySection>
      <StorySection title="Podepsaná" layout="column">
        <SignaturePad signature={sampleSignature} onChange={noop} {...texts} />
      </StorySection>
      <StorySection title="Vypnutá (ukládá se)" layout="column">
        <SignaturePad signature={sampleSignature} onChange={noop} disabled {...texts} />
      </StorySection>
    </StoryPage>
  ),
};

export const Try: Story = {
  name: 'Zkusit',
  render: () => <Drawable />,
};
