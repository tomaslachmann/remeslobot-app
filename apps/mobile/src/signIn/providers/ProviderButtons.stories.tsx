import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { AppleSignInButton } from './apple/AppleSignInButton';
import { appleShown } from './appleShown';
import { GoogleSignInButton } from './google/GoogleSignInButton';

const meta = {
  title: 'Přihlášení/Poskytovatelé',
  component: GoogleSignInButton,
  args: { busy: false, disabled: false, onPress: () => undefined },
} satisfies Meta<typeof GoogleSignInButton>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Tlačítka Apple a Google podle pravidel značek v klidu, při „pracuju“ a vypnutá (když běží
 * jiný způsob přihlášení). Apple je systémové tlačítko, jeho text je v jazyce zařízení;
 * jen na iOS.
 */
export const AllStates: Story = { name: 'Stavy', render: () => <States /> };

function States() {
  const noop = () => undefined;

  return (
    <StoryPage>
      {appleShown ? (
        <StorySection title="Apple · klid / pracuju / vypnuté" layout="column">
          <AppleSignInButton busy={false} disabled={false} onPress={noop} />
          <AppleSignInButton busy disabled={false} onPress={noop} />
          <AppleSignInButton busy={false} disabled onPress={noop} />
        </StorySection>
      ) : null}
      <StorySection title="Google · klid / pracuju / vypnuté" layout="column">
        <GoogleSignInButton busy={false} disabled={false} onPress={noop} />
        <GoogleSignInButton busy disabled={false} onPress={noop} />
        <GoogleSignInButton busy={false} disabled onPress={noop} />
      </StorySection>
    </StoryPage>
  );
}
