import type { Meta, StoryObj } from '@storybook/react-native';
import { Button } from '@/ui/controls/button/Button';
import { Screen } from '@/ui/screen/Screen';
import { AppleSignInButton } from '@/signIn/providers/apple/AppleSignInButton';
import { appleShown } from '@/signIn/providers/appleShown';
import { GoogleSignInButton } from '@/signIn/providers/google/GoogleSignInButton';
import { welcomeTexts } from './welcomeTexts';

/**
 * Uvítání (14a) se všemi akcemi bez navigace a serveru: `WelcomeScreen` potřebuje router
 * a služby, příběh skládá stejnou obrazovku z `Screen` a tlačítek.
 */
const meta = {
  title: 'Přihlášení/Uvítání',
  component: Screen,
  parameters: { layout: 'fullscreen' },
  args: { heading: 'display', ...welcomeTexts },
} satisfies Meta<typeof Screen>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Telefon, Apple (jen iOS), Google a „Už mám účet“ jako odkaz. */
export const Welcome: Story = {
  name: 'Uvítání',
  render: (args) => (
    <Screen
      {...args}
      actions={
        <>
          <Button label="Začít s telefonem" onPress={() => undefined} />
          {appleShown ? <AppleSignInButton busy={false} disabled={false} onPress={() => undefined} /> : null}
          <GoogleSignInButton busy={false} disabled={false} onPress={() => undefined} />
          <Button label="Už mám účet" variant="link" onPress={() => undefined} />
        </>
      }
    />
  ),
};
