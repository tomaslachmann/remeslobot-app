import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { base } from './proposalSamples';

/**
 * Uložení nepotvrzené položky do ceníku (#524, #1552): větu skládá server i s cenou a sazbou DPH,
 * karta ji jen ukáže. Příkaz ceníku musí podepsat zařízení (`requires_signature`; podpis je #276).
 */
const confirmItem: ProposalOf<'approval'> = {
  ...base,
  id: 'p-confirm-item',
  type: 'approval',
  payload: {
    text: 'Uložit do ceníku „Pokládka vinylu“ za 350 Kč/m² bez DPH, DPH 21 %?',
    command: { type: 'confirm_price_list_item', input: { item_id: 'i-1', expected_version: 1, vat_code: 'standard' } },
  },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  requires_signature: true,
};

/** Položky z jedné fotky (#63): seznam skládá server, jeden podpis potvrdí všechny. */
const confirmPhotoItems: ProposalOf<'approval'> = {
  ...confirmItem,
  id: 'p-confirm-photo-items',
  payload: {
    text: 'Uložit do ceníku tyhle položky z fotky?\n- Kotvení lišt za 40,50 Kč/m bez DPH, DPH 21 %\n- Montáž za 550 Kč/h bez DPH, DPH 21 %',
    command: { type: 'confirm_price_list_items', input: { photo_id: 'f-1', items: [{ item_id: 'i-1', expected_version: 1, vat_code: 'standard' }, { item_id: 'i-2', expected_version: 1, vat_code: 'standard' }] } },
  },
};

/** Nová cena položky, která už v ceníku je. */
const changePrice: ProposalOf<'approval'> = {
  ...confirmItem,
  id: 'p-change-price',
  payload: { text: 'Změnit cenu pokládky na 380 Kč/m²?', command: { type: 'change_price_list_item_price', input: { item_id: 'i-1' } } },
};

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: ProposalOf<'approval'> }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Schválení ceníku', component: ProposalCard, args: { proposal: confirmItem, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Příkazy ceníku: věta ze serveru a podpis zařízení. */
export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Uložení do ceníku · s podpisem" layout="column">
        <Shown proposal={confirmItem} />
      </StorySection>
      <StorySection title="Položky z fotky · s podpisem" layout="column">
        <Shown proposal={confirmPhotoItems} />
      </StorySection>
      <StorySection title="Nová cena v ceníku · s podpisem" layout="column">
        <Shown proposal={changePrice} />
      </StorySection>
    </StoryPage>
  ),
};
