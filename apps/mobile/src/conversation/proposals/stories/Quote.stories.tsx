import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-native';
import { View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { spacing } from '@/ui/theme';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import { SignatureSheet } from '@/conversation/proposals/signature/SignatureSheet';
import { quoteProposal, resendDocumentProposal } from './proposalSamples';

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const meta = {
  title: 'Rozhovor/Karta nabídky',
  component: ProposalCard,
  args: { proposal: quoteProposal(), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop },
  // Karta roste s obsahem a nese si ji rozhovor: žádný vnitřní posuvník, jen vnější odsazení.
  decorators: [
    (Story) => (
      <View style={{ padding: spacing.l }}>
        <Story />
      </View>
    ),
  ],
} satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Karta „Poslat nabídku?“ (#1531, #1532, #2011) ze tvaru vstupu `send_quote`: položky se sazbou, rekapitulace DPH,
 * znění zprávy, která zákazníkovi odejde (ze serveru), a částka. Podpis nese potvrzovací list ({@link InSignatureSheet}).
 */
export const Default: Story = { name: 'Poslat nabídku · schválit podpisem' };

/** Sazba DPH je odhad: položka je označená a schválení je vypnuté. Karta roste s obsahem, nemá vnitřní posuvník. */
export const EstimatedRate: Story = { name: 'Poslat nabídku · sazba je odhad', args: { proposal: quoteProposal({ estimated: true }) } };

/** „Poslat znovu?“ (#1512): doklad s položkami a znění zprávy, která odejde znovu; bez podpisu. */
export const Resend: Story = { name: 'Poslat znovu · doklad s položkami', args: { proposal: resendDocumentProposal() } };

/** Tatáž karta v potvrzovacím listu před podpisem (#1784): věta, položky, znění zprávy, částka a „Podepsat a schválit“. */
export const InSignatureSheet: Story = {
  name: 'Karta v listu podpisu',
  render: () => <SignatureSheetDemo />,
};

function SignatureSheetDemo() {
  const [open, setOpen] = useState(true);

  return (
    <View>
      <Button variant="secondary" size="M" label="Otevřít list podpisu" onPress={() => setOpen(true)} />
      <SignatureSheet proposal={open ? quoteProposal() : null} reader={null} method="faceId" onConfirm={() => setOpen(false)} onClose={() => setOpen(false)} />
    </View>
  );
}
