import type { Meta, StoryObj } from '@storybook/react-native';
import { AppleSignInButton } from '../../signIn/providers/apple/AppleSignInButton';
import { GoogleSignInButton } from '../../signIn/providers/google/GoogleSignInButton';
import { Button } from '../controls/button/Button';
import { Loading } from './Loading';
import { Screen } from './Screen';

/**
 * Akce jsou prvky Reactu, proto je příběhy skládají v `render`, ne v `args`: Storybook
 * z argumentů odvozuje typy a prvek s kontextem navigace by procházel do hloubky.
 */
const meta = {
  title: 'Obrazovka',
  component: Screen,
  parameters: { layout: 'fullscreen' },
  args: { title: 'Asistent, který za tebe vyřídí papíry.', subtitle: 'Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu.' },
} satisfies Meta<typeof Screen>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Uvítání (14a): velký nadpis uprostřed, úvodní věta, akce dole na dosah palce. */
export const Uvitani: Story = {
  name: 'Uvítání',
  args: { heading: 'display' },
  render: (args) => (
    <Screen
      {...args}
      actions={
        <>
          <Button label="Začít s telefonem" onPress={() => undefined} />
          <AppleSignInButton busy={false} disabled={false} onPress={() => undefined} />
          <GoogleSignInButton busy={false} disabled={false} onPress={() => undefined} />
          <Button label="Už mám účet" variant="link" onPress={() => undefined} />
        </>
      }
    />
  ),
};

/** Krok registrace (14a) s chybou pod obsahem. */
export const Krok: Story = {
  args: {
    heading: 'step',
    title: 'Zadej kód z SMS',
    subtitle: 'Poslali jsme ho na +420 777 123 456.',
    error: 'Kód nesedí. Zkus ho opsat znovu.',
  },
  render: (args) => <Screen {...args} actions={<Button label="Pokračovat" onPress={() => undefined} />} />,
};

/** Čekání na data ze serveru. */
export const Nacitani: Story = { name: 'Načítání', render: () => <Loading /> };
