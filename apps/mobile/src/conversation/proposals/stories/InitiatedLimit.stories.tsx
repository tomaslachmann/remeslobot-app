import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const card = { id: 'p-limit', type: 'question', status: 'pending', appointments: [] as OpenProposal['appointments'], free_text_field: 'text', requires_signature: false, created_at: '2026-11-07T09:00:00Z', room_id: 'r-1', turn_id: null } as const;

const horakova: NonNullable<OpenProposal['customer']> = {
  id: '0192f0c1-7a3e-7000-8000-000000000003',
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
  identifier: '+420603118427',
};

const MESSAGE = 'Dobrý den, zítra v 8:00 dorazí technik na výměnu baterie.';

type Asked = { readonly text?: string; readonly channel?: string; readonly recipient?: { readonly address: string; readonly name?: string }; readonly customer?: OpenProposal['customer']; readonly room?: string | null };

/** Otázka ke stažené zprávě: možnosti posílá server, text zprávy nese až karta založená po #685, kanál po #781; adresu (`recipient`) doplňuje server při čtení (#788). */
const asked = ({ text, channel, recipient, customer, room = 'r-1' }: Asked = {}): ProposalOf<'question'> => ({
  ...card,
  room_id: room,
  ...(customer ? { customer } : {}),
  ...(recipient ? { recipient: { channel: channel ?? 'sms', ...recipient } } : {}),
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3, withdrawal: { message_id: 'm-1', attempt: 1, ...(text === undefined ? {} : { text }), ...(channel === undefined ? {} : { channel }) } },
  answer_options: [{ option: 'send_anyway' }, { option: 'do_not_send' }],
});

const question = asked({ text: MESSAGE, channel: 'sms', recipient: { address: '+420603118427' }, customer: horakova });
const email = asked({ text: MESSAGE, channel: 'email', recipient: { address: 'jana.horakova@example.cz' }, customer: horakova });
const contactPerson = asked({ text: MESSAGE, channel: 'sms', recipient: { address: '+420777111222', name: 'Pavel Novák' }, customer: horakova });
const noAddress = asked({ text: MESSAGE, channel: 'sms', customer: horakova });
const noChannel = asked({ text: MESSAGE, customer: horakova });
const noForms = asked({ text: MESSAGE, channel: 'sms', customer: { ...horakova, short_name: null, name_forms: null } });
const onlyIdentifier = asked({ text: MESSAGE, channel: 'sms', customer: { ...horakova, name: null, short_name: null, initial: null, name_forms: null } });
const hiddenNumber = asked({ text: MESSAGE, channel: 'sms' });
const noRoom = asked({ text: MESSAGE, channel: 'sms', room: null });
const withoutMessage = asked({ channel: 'sms', customer: horakova });
const longMessage = asked({ text: 'Dobrý den, posílám souhrn domluvené práce, termín i co je potřeba připravit předem. '.repeat(8), channel: 'sms', customer: horakova });

/** Otázka založená před #682: bez odkazu na zprávu a bez možností. */
const legacy: ProposalOf<'question'> = { ...card, payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3 }, answer_options: [] };

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;
const { sendAnyway, doNotSend } = proposalTexts.initiatedLimit;

const Shown = ({ proposal = question, state = idle }: { proposal?: ProposalOf<'question'>; state?: ProposalState }) => <ProposalCard proposal={proposal} state={state} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Strop zpráv', component: ProposalCard, args: { proposal: question, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Otázka s možnostmi ze serveru, její stavy a starší karta bez možností. */
export const Cards: Story = {
  name: 'Karty',
  render: () => (
    <StoryPage>
      <StorySection title="Poslat i tak, nebo neposílat · kanál, adresa a text v bublině" layout="column">
        <Shown />
      </StorySection>
      <StorySection title="E-mail · kanál bez ikony, adresa pod ním" layout="column">
        <Shown proposal={email} />
      </StorySection>
      <StorySection title="Příjemce je kontaktní osoba · adresa pod jeho jménem" layout="column">
        <Shown proposal={contactPerson} />
      </StorySection>
      <StorySection title="Bez adresy · člověk bez kontaktu nebo kam zpráva nepůjde" layout="column">
        <Shown proposal={noAddress} />
      </StorySection>
      <StorySection title="Bez kanálu · založená před #781" layout="column">
        <Shown proposal={noChannel} />
      </StorySection>
      <StorySection title="Bez tvarů jména" layout="column">
        <Shown proposal={noForms} />
      </StorySection>
      <StorySection title="Jen identifikátor" layout="column">
        <Shown proposal={onlyIdentifier} />
      </StorySection>
      <StorySection title="Neznámý ze skrytého čísla" layout="column">
        <Shown proposal={hiddenNumber} />
      </StorySection>
      <StorySection title="Bez místnosti" layout="column">
        <Shown proposal={noRoom} />
      </StorySection>
      <StorySection title="Dlouhý text se zalomí celý" layout="column">
        <Shown proposal={longMessage} />
      </StorySection>
      <StorySection title="Bez textu zprávy · založená před #685" layout="column">
        <Shown proposal={withoutMessage} />
      </StorySection>
      <StorySection title="Odesílá se" layout="column">
        <Shown state={{ ...idle, busy: sendAnyway }} />
      </StorySection>
      <StorySection title="Neprošlo, ťuknutí to zkusí znovu" layout="column">
        <Shown state={{ ...idle, failure: 'Nepodařilo se spojit se serverem.' }} />
      </StorySection>
      <StorySection title="Stopa po „Poslat i tak“" layout="column">
        <Shown state={{ ...idle, outcome: proposalTexts.answered(sendAnyway) }} />
      </StorySection>
      <StorySection title="Stopa po „Neposílat“" layout="column">
        <Shown state={{ ...idle, outcome: proposalTexts.answered(doNotSend) }} />
      </StorySection>
      <StorySection title="Starší karta · bez možností" layout="column">
        <Shown proposal={legacy} />
      </StorySection>
    </StoryPage>
  ),
};
