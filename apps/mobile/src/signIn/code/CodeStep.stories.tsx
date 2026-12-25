import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { Button } from '@/ui/controls/button/Button';
import { CodeStepView } from './CodeStep';

/** Krok s kódem z e-mailu (#210) bez serveru a navigace; kód z SMS vypadá stejně, liší se texty. */
const noop = () => undefined;

const meta = {
  title: 'Přihlášení/Kód z e-mailu',
  component: CodeStepView,
  parameters: { layout: 'fullscreen' },
  args: {
    title: 'Zadej kód z e-mailu',
    subtitle: 'Poslali jsme ho na jan@example.cz.',
    inputLabel: 'Kód z e-mailu',
    code: '482',
    codeLength: 6,
    error: null,
    submitting: false,
    resending: false,
    remaining: 42,
    onChange: noop,
    onSubmit: noop,
    onResend: noop,
  },
  // Akce je prvek Reactu, proto vzniká v `render`, ne v `args`: Storybook by ho procházel do hloubky.
  render: (args) => <CodeStepView {...args} extraAction={<Button label="Změnit e-mail" variant="link" onPress={noop} />} />,
} satisfies Meta<typeof CodeStepView>;

export default meta;

type Story = StoryObj<typeof meta>;

export const Entering: Story = { name: 'Zadávání' };
export const Sending: Story = { name: 'Odesílám', args: { code: '482913', submitting: true } };
export const Wrong: Story = { name: 'Špatný nebo prošlý kód', args: { code: '000000', remaining: 0, error: 'Kód nesouhlasí nebo vypršel.' } };
export const Locked: Story = { name: 'Příliš pokusů', args: { code: '000000', remaining: 0, error: 'Příliš mnoho špatných pokusů, zkus to později.' } };
export const Offline: Story = { name: 'Bez sítě', args: { code: '482913', remaining: 0, error: networkFailure.message } };
