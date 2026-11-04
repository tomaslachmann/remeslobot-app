import type { Meta, StoryObj } from '@storybook/react-native';
import { Button } from '../button/Button';
import type { ScreenHeadingName } from './screenHeadings';
import { Loading } from './Loading';
import { Screen } from './Screen';

const meta = {
  title: 'Obrazovka',
  component: Screen,
  parameters: { layout: 'fullscreen' },
  args: { title: 'Asistent, který za tebe vyřídí papíry.', subtitle: 'Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu.' },
} satisfies Meta<typeof Screen>;

export default meta;

type Story = StoryObj<typeof meta>;

const actions = (
  <>
    <Button label="Začít s telefonem" onPress={() => undefined} />
    <Button label="Už mám účet" variant="secondary" onPress={() => undefined} />
  </>
);

/** Uvítání (14a): velký nadpis, úvodní věta, akce dole na dosah palce. */
export const Uvitani: Story = { name: 'Uvítání', args: { heading: 'display' satisfies ScreenHeadingName, actions } };

/** Krok registrace (14a) s chybou pod obsahem. */
export const Krok: Story = {
  args: {
    heading: 'step',
    title: 'Zadej kód z SMS',
    subtitle: 'Poslali jsme ho na +420 777 123 456.',
    error: 'Kód nesedí. Zkus ho opsat znovu.',
    actions: <Button label="Pokračovat" onPress={() => undefined} />,
  },
};

/** Čekání na data ze serveru. */
export const Nacitani: Story = { name: 'Načítání', render: () => <Loading /> };
