import type { Meta, StoryObj } from '@storybook/react-native';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { appointment, base } from './proposalSamples';

type Enquiry = NonNullable<OpenProposal['enquiry']>;

const customer = { id: 'c-1', name: 'Eva Kučerová', short_name: 'Kučerová', initial: 'K', name_forms: null, identifier: '+420 731 000 111' };
const site = { address: 'Na Petřinách 12, Praha 6', verified: true };
const about = 'Chce položit vinyl v kuchyni a v chodbě, dohromady asi 25 m². Starou dlažbu chce nechat pod ním.';
const full: Enquiry = { job_id: 'job-1', title: 'Podlaha v kuchyni', site, brief: { about, open: 'Čeká se na fotky dlažby od zákazníka.' }, company_brief: null };

/** Karta poptávky: oznámení s `payload.job_id`, fakta a zápis skládá výpis do `enquiry` (#1198). */
const enquiryCard = (id: string, enquiry: Enquiry, references: Partial<ProposalOf<'notice'>> = {}): ProposalOf<'notice'> => ({
  ...base,
  id,
  type: 'notice',
  payload: { text: `Nová poptávka: ${enquiry.title}`, job_id: enquiry.job_id },
  answer_options: [{ acknowledged: true }],
  room_id: 'r-1',
  customer,
  enquiry,
  ...references,
});

const first = enquiryCard('p-enquiry-first', { ...full, site: null, brief: null });
const withoutSite = enquiryCard('p-enquiry-no-site', { ...full, site: null, brief: { about, open: 'Adresu zákazník zatím nedal, řekne ji až u zaměření.' } });
const unverified = enquiryCard('p-enquiry-unverified', { ...full, site: { ...site, verified: false } });
const settled = enquiryCard('p-enquiry-settled', { ...full, brief: { about, open: '' } });
const nameless = enquiryCard('p-enquiry-nameless', full, { customer: { ...customer, name: null, short_name: null, initial: null } });
const { customer: _customer, ...hidden } = enquiryCard('p-enquiry-hidden', { ...full, site: null });
const scheduled = enquiryCard('p-enquiry-scheduled', full, {
  appointments: [{ ...appointment('a-5', 'Eva Kučerová', 'Kučerová', '2026-11-11T10:00', '2026-11-11T10:30', 'Podlaha v kuchyni'), state: 'awaiting_customer' }],
});

const withMessage = enquiryCard('p-enquiry-message', full, {
  customer_message: { customer: 'Eva Kučerová', customer_short: 'Kučerová', text: 'Dobrý den, potřebovala bych položit vinyl v kuchyni a v chodbě.', truncated: false, channel: 'sms', received_at: new Date(Date.now() - 25 * 60_000).toISOString() },
});

/** Karta termínu, která kartu poptávky zastupuje: nese tytéž řádky a zápis. */
const appointmentRequest: ProposalOf<'question'> = {
  ...base,
  id: 'p-enquiry-request',
  type: 'question',
  payload: { kind: 'appointment_request', appointment_id: 'a-3', version: 3 },
  appointments: [appointment('a-3', 'Eva Kučerová', 'Kučerová', '2026-11-11T10:00', '2026-11-11T10:30', 'Podlaha v kuchyni')],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
  free_text_field: 'text',
  room_id: 'r-1',
  customer,
  job_sites: [{ id: 'job-1', title: 'Podlaha v kuchyni', site }],
  enquiry: full,
};
const appointmentRequestWithoutSite: ProposalOf<'question'> = { ...appointmentRequest, id: 'p-enquiry-request-no-site', job_sites: [], enquiry: withoutSite.enquiry };

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const noop = () => undefined;

const Shown = ({ proposal }: { proposal: OpenProposal }) => <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={noop} onOpenRoom={noop} />;

const meta = { title: 'Rozhovor/Karta poptávky', component: ProposalCard, args: { proposal: enquiryCard('p-enquiry', full), state: idle, arriving: false, onChoose: noop, onOpenRoom: noop } } satisfies Meta<typeof ProposalCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Karta poptávky (#1199): fakta ze záznamů a pod nimi zápis poptávky jako podklad z rozhovoru. */
export const EnquiryCard: Story = {
  name: 'Karta poptávky',
  render: () => (
    <StoryPage>
      <StorySection title="Po první zprávě · bez adresy a zápisu" layout="column">
        <Shown proposal={first} />
      </StorySection>
      <StorySection title="Doplněná · adresa a zápis" layout="column">
        <Shown proposal={enquiryCard('p-enquiry-full', full)} />
      </StorySection>
      <StorySection title="Adresu zákazník nedal" layout="column">
        <Shown proposal={withoutSite} />
      </StorySection>
      <StorySection title="Neověřená adresa" layout="column">
        <Shown proposal={unverified} />
      </StorySection>
      <StorySection title="Nic otevřeného" layout="column">
        <Shown proposal={settled} />
      </StorySection>
      <StorySection title="S termínem ve výpisu" layout="column">
        <Shown proposal={scheduled} />
      </StorySection>
      <StorySection title="Se zprávou zákazníka · jméno jen v hlavičce" layout="column">
        <Shown proposal={withMessage} />
      </StorySection>
      <StorySection title="Bez jména · číslo" layout="column">
        <Shown proposal={nameless} />
      </StorySection>
      <StorySection title="Skryté číslo" layout="column">
        <Shown proposal={hidden} />
      </StorySection>
    </StoryPage>
  ),
};

/** Karta termínu kartu poptávky zastupuje a nese tytéž řádky podkladů. */
export const AppointmentCard: Story = {
  name: 'Karta termínu s poptávkou',
  render: () => (
    <StoryPage>
      <StorySection title="S adresou a zápisem" layout="column">
        <Shown proposal={appointmentRequest} />
      </StorySection>
      <StorySection title="Adresu zákazník nedal" layout="column">
        <Shown proposal={appointmentRequestWithoutSite} />
      </StorySection>
    </StoryPage>
  ),
};
