import type { Meta, StoryObj } from '@storybook/react-native';
import { Button } from '@/ui/controls/button/Button';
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

/**
 * Velký nadpis uvítání (14a) uprostřed, úvodní věta, akce dole na dosah palce. Celé uvítání
 * s tlačítky Apple a Google je v příběhu „Přihlášení / Uvítání“ (`signIn/welcome`), vrstva
 * `ui` přihlášení nezná.
 */
export const Welcome: Story = {
  name: 'Uvítání',
  args: { heading: 'display' },
  render: (args) => (
    <Screen
      {...args}
      actions={
        <>
          <Button label="Začít s telefonem" onPress={() => undefined} />
          <Button label="Už mám účet" variant="link" onPress={() => undefined} />
        </>
      }
    />
  ),
};

/** Krok registrace (14a) s chybou pod obsahem. */
export const Step: Story = {
  name: 'Krok',
  args: {
    heading: 'step',
    title: 'Zadej kód z SMS',
    subtitle: 'Poslali jsme ho na +420 777 123 456.',
    error: 'Kód nesedí. Zkus ho opsat znovu.',
  },
  render: (args) => <Screen {...args} actions={<Button label="Pokračovat" onPress={() => undefined} />} />,
};

/** Čekání na data ze serveru. */
export const LoadingState: Story = { name: 'Načítání', render: () => <Loading /> };
