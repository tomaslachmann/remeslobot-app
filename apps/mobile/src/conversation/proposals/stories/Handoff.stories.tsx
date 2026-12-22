import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { ProposalCard, type CardLinks, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';
import type { CustomerMessage, ProposalOf } from '@/conversation/proposals/proposalModule';

/** Téma a požadovaná sleva (server je posílá, jen když Bára předala tvrzením, #629) a jestli zákazník dostane šablonu předání. */
type Topic = Partial<Pick<QuestionPayloadOf<'handoff'>, 'topic_kind' | 'requested_discount_bp' | 'customer_notified' | 'done_writes' | 'waiting_cards' | 'payment'>>;

/** Předání z výpisu; `customer_message` jen když ho server pošle. */
const handoff = (id: string, message?: CustomerMessage, topic: Topic = {}): ProposalOf<'question'> => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'handoff', reason: 'retries_exhausted', after_input_id: 'i-1', last_input_id: 'i-2', pending_tools: [], customer_notified: true, ...topic },
  appointments: [],
  answer_options: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
});

/** Okamžik přijetí před `minutes` minutami, ať příběh ukáže „dnes“ i za měsíc. */
const minutesAgo = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();

/** Kanál a čas zprávy, jak je server posílá vždy. */
const received = { channel: 'sms', received_at: minutesAgo(25) };

/** Dlouhý mail, který server zkrátil na 500 znaků. */
const longText = `${'Dobrý den, podlaha v chodbě se u vchodových dveří zvedá a mezi lamelami jsou škvíry. '.repeat(6)}`.slice(0, 500);

const named = handoff('p-handoff-named', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie pod umyvadlem a voda teče do skříňky. Můžete se na to podívat ještě tento týden?', truncated: false, ...received });
const nameless = handoff('p-handoff-nameless', { customer: null, text: 'Kdy přijedete?', truncated: false, ...received });
const empty = handoff('p-handoff-empty', { customer: 'Petr Dvořák', customer_short: 'Dvořák', text: '', truncated: false, ...received });
const truncated = handoff('p-handoff-truncated', { customer: 'Jana Horáková', customer_short: 'Horáková', text: longText, truncated: true, ...received });
const lastWeek = handoff('p-handoff-last-week', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Ještě k té baterii.', truncated: false, channel: 'email', received_at: minutesAgo(3 * 24 * 60) });
const older = handoff('p-handoff-older', { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Ještě k té baterii.', truncated: false, channel: 'storefront', received_at: minutesAgo(20 * 24 * 60) });
const unknownChannel = handoff('p-handoff-unknown-channel', { customer: 'Petr Dvořák', customer_short: 'Dvořák', text: 'Dobrý den.', truncated: false, ...received, channel: 'holub' });
const without = handoff('p-handoff-without');

const thanks = { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'díky', truncated: false, ...received };
const discount = handoff('p-handoff-discount', thanks, { topic_kind: 'discount', requested_discount_bp: 2000 });
const discountFraction = handoff('p-handoff-discount-fraction', thanks, { topic_kind: 'discount', requested_discount_bp: 1250 });
const discountUnspecified = handoff('p-handoff-discount-unspecified', thanks, { topic_kind: 'discount', requested_discount_bp: null });
const complaint = handoff('p-handoff-complaint', thanks, { topic_kind: 'complaint' });
const workDate = handoff('p-handoff-work-date', thanks, { topic_kind: 'work_date' });
const otherTopic = handoff('p-handoff-other', thanks, { topic_kind: 'other' });
const noTopic = handoff('p-handoff-no-topic', thanks);

/** Zákazník se ozval k platbě (#1522): volby posílá server a jsou stejné s fakturou na kartě i bez ní. */
const paymentChoices = ['Zaplatil', 'Nezaplatil, připomeň', 'Zatím nepřipomínat'].map((option) => ({ option }));
const paid = { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Dobrý den, tu fakturu jsem platila minulý týden převodem.', truncated: false, ...received };
const saidAt = '2026-12-22T09:00:00+00:00';
const paymentInvoice: ProposalOf<'question'> = {
  ...handoff('p-handoff-payment', paid, { topic_kind: 'payment', payment: { said_at: saidAt, invoice: { document_id: 'd-1', number: '2026000015', outstanding: 1240000, currency: 'CZK' } } }),
  answer_options: paymentChoices,
};
const paymentPlain: ProposalOf<'question'> = { ...handoff('p-handoff-payment-plain', paid, { topic_kind: 'payment', payment: { said_at: saidAt } }), answer_options: paymentChoices };

const withoutReply = { customer_notified: false };
const withoutReplyPlain = handoff('p-handoff-without-reply', undefined, withoutReply);
const withoutReplyMessage = handoff('p-handoff-without-reply-message', thanks, withoutReply);
const withoutReplyDiscount = handoff('p-handoff-without-reply-discount', thanks, { ...withoutReply, topic_kind: 'discount', requested_discount_bp: 2000 });
const withoutReplyComplaint = handoff('p-handoff-without-reply-complaint', thanks, { ...withoutReply, topic_kind: 'complaint' });
const withoutReplyWorkDate = handoff('p-handoff-without-reply-work-date', thanks, { ...withoutReply, topic_kind: 'work_date' });

const cost = 'Náklad 2 000 Kč za cestu je zapsaný k zakázce Koupelna u Nováka.';
const payment = 'Platba 5 000 Kč k faktuře 2026000003 je zapsaná.';
/** Předání zálohou tahu řemeslníka (#1726): bez místnosti a tématu, s tím, co tah stihl a co založil. */
const afterTurn = (id: string, topic: Topic): ProposalOf<'question'> => ({ ...handoff(id, undefined, topic), room_id: null });
const oneWrite = afterTurn('p-handoff-one-write', { done_writes: [cost] });
const writes = afterTurn('p-handoff-writes', { done_writes: [cost, payment] });
const writeAndCard = afterTurn('p-handoff-write-card', { done_writes: [cost], waiting_cards: ['p-quote'] });
const twoCards = afterTurn('p-handoff-two-cards', { waiting_cards: ['p-quote', 'p-invoice'] });

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;
/** V příběhu jsou všechny odkazované karty „v rozhovoru“; ťuknutí nic nedělá. */
const allCards: CardLinks = { has: () => true, open: noop };

const Shown = ({ proposal }: { proposal: ProposalOf<'question'> }) => (
  <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} cardLinks={allCards} />
);

const meta = { title: 'Rozhovor/Předání', component: ProposalCard, args: { proposal: named, state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Karta předání: kdo a co chtěl (#645, #171), podle citátu zprávy z 20a. */
export const CustomerMessages: Story = {
  name: 'Kdo a co chtěl',
  render: () => (
    <StoryPage>
      <StorySection title="Se jménem" layout="column">
        <Shown proposal={named} />
      </StorySection>
      <StorySection title="Zákazník bez jména" layout="column">
        <Shown proposal={nameless} />
      </StorySection>
      <StorySection title="Prázdná zpráva · jen jméno" layout="column">
        <Shown proposal={empty} />
      </StorySection>
      <StorySection title="Zkrácená zpráva · 500 znaků" layout="column">
        <Shown proposal={truncated} />
      </StorySection>
      <StorySection title="Do týdne · den a čas" layout="column">
        <Shown proposal={lastWeek} />
      </StorySection>
      <StorySection title="Starší · datum" layout="column">
        <Shown proposal={older} />
      </StorySection>
      <StorySection title="Neznámý kanál · jen čas" layout="column">
        <Shown proposal={unknownChannel} />
      </StorySection>
      <StorySection title="Bez zprávy · jen věta" layout="column">
        <Shown proposal={without} />
      </StorySection>
    </StoryPage>
  ),
};

/** Karta předání říká, o co jde (#712), i když poslední zpráva je jen „díky“. */
export const Topics: Story = {
  name: 'O co jde',
  render: () => (
    <StoryPage>
      <StorySection title="Sleva · 20 %" layout="column">
        <Shown proposal={discount} />
      </StorySection>
      <StorySection title="Sleva · 12,5 %" layout="column">
        <Shown proposal={discountFraction} />
      </StorySection>
      <StorySection title="Sleva bez výše" layout="column">
        <Shown proposal={discountUnspecified} />
      </StorySection>
      <StorySection title="Stížnost" layout="column">
        <Shown proposal={complaint} />
      </StorySection>
      <StorySection title="Termín práce" layout="column">
        <Shown proposal={workDate} />
      </StorySection>
      <StorySection title="Platba · jedna nezaplacená faktura" layout="column">
        <Shown proposal={paymentInvoice} />
      </StorySection>
      <StorySection title="Platba · bez faktury na kartě" layout="column">
        <Shown proposal={paymentPlain} />
      </StorySection>
      <StorySection title="Něco jiného · obecná věta" layout="column">
        <Shown proposal={otherTopic} />
      </StorySection>
      <StorySection title="Bez tématu · obecná věta" layout="column">
        <Shown proposal={noTopic} />
      </StorySection>
    </StoryPage>
  ),
};

/** Zákazník k předané věci nedostane šablonu předání (#171): věta navíc pod větou tématu, u všech témat stejná. */
export const CustomerWithoutReply: Story = {
  name: 'Zákazník bez odpovědi',
  render: () => (
    <StoryPage>
      <StorySection title="Obecná věta · bez zprávy" layout="column">
        <Shown proposal={withoutReplyPlain} />
      </StorySection>
      <StorySection title="Obecná věta · se zprávou" layout="column">
        <Shown proposal={withoutReplyMessage} />
      </StorySection>
      <StorySection title="Sleva · 20 %" layout="column">
        <Shown proposal={withoutReplyDiscount} />
      </StorySection>
      <StorySection title="Stížnost" layout="column">
        <Shown proposal={withoutReplyComplaint} />
      </StorySection>
      <StorySection title="Termín práce" layout="column">
        <Shown proposal={withoutReplyWorkDate} />
      </StorySection>
    </StoryPage>
  ),
};

/** Předání po neúspěšném tahu (#1726): co tah stihl zapsat (věty od serveru) a odkazy na karty, které založil. */
export const AfterTurn: Story = {
  name: 'Co tah stihl',
  render: () => (
    <StoryPage>
      <StorySection title="Jeden zápis" layout="column">
        <Shown proposal={oneWrite} />
      </StorySection>
      <StorySection title="Dva zápisy" layout="column">
        <Shown proposal={writes} />
      </StorySection>
      <StorySection title="Zápis a karta ke schválení" layout="column">
        <Shown proposal={writeAndCard} />
      </StorySection>
      <StorySection title="Dvě karty · s pořadím" layout="column">
        <Shown proposal={twoCards} />
      </StorySection>
    </StoryPage>
  ),
};
