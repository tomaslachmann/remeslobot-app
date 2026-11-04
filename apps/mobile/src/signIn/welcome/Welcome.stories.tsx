import type { Meta, StoryObj } from '@storybook/react-native';
import { Button } from '../../ui/controls/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { AppleSignInButton } from '../providers/apple/AppleSignInButton';
import { appleShown } from '../providers/appleShown';
import { GoogleSignInButton } from '../providers/google/GoogleSignInButton';

/**
 * Uvítání (14a) se všemi akcemi bez navigace a serveru: `WelcomeScreen` potřebuje router
 * a služby, příběh skládá stejnou obrazovku z `Screen` a tlačítek.
 */
const meta = {
  title: 'Přihlášení/Uvítání',
  component: Screen,
  parameters: { layout: 'fullscreen' },
  args: {
    heading: 'display',
    title: 'Asistent, který za tebe vyřídí papíry.',
    subtitle: 'Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu.',
  },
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
