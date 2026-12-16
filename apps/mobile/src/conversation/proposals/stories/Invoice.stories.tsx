import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import { invoiceProposal } from './proposalSamples';

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const meta = {
  title: 'Rozhovor/Karta faktury',
  component: ProposalCard,
  args: { proposal: invoiceProposal(), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop },
} satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * Karta „Vystavit a poslat“ (#1507) z tvaru vstupu `issue_invoice` (#1160): komu a kudy, platba, položky se sazbou,
 * rekapitulace DPH a k úhradě. Podržení položky nebo „Celý náhled“ rozbalí v kartě jen to, co nahoře není (údaje odběratele nad jméno, bankovní účet, součty); sbalit jde tlačítkem. Když nic takového není, tlačítko chybí.
 */
export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Schválit podpisem · bez odhadu sazby" layout="column">
        <ProposalCard proposal={invoiceProposal()} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Sazba je odhad · schválení vypnuté s důvodem" layout="column">
        <ProposalCard proposal={invoiceProposal({ estimated: true })} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Bez kanálu · zákazníkovi chybí kontakt" layout="column">
        <ProposalCard proposal={invoiceProposal({ channel: null })} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Bez kanálu · zákazník nechce zprávy" layout="column">
        <ProposalCard proposal={invoiceProposal({ channel: null, unsent: 'customer_refused' })} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />
      </StorySection>
    </StoryPage>
  ),
};

const revise = async () => true;

/**
 * Přepsání ceny, množství a sazby na kartě (#1510): ťuknutí na položku ji otevře, uložení pošle všechny položky
 * s verzí konceptu a server kartu nahradí novou. Částky aplikace nepočítá. Neplátce DPH sazbu nemá.
 */
export const Editing: Story = {
  name: 'Přepis položky',
  render: () => (
    <StoryPage>
      <StorySection title="Ťukni na položku a přepiš · plátce DPH" layout="column">
        <ProposalCard proposal={invoiceProposal()} state={idle} arriving={false} onChoose={noop} onReviseLines={revise} onOpenRoom={noop} />
      </StorySection>
      <StorySection title="Odesílá se · položky i pole jsou neaktivní" layout="column">
        <ProposalCard proposal={invoiceProposal()} state={{ ...idle, busy: 'Uložit' }} arriving={false} onChoose={noop} onReviseLines={revise} onOpenRoom={noop} />
      </StorySection>
    </StoryPage>
  ),
};
