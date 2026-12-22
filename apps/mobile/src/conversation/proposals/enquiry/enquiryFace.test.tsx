import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { resetNativeSystem, setPlatform } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, labelledOf, renderNative, rerenderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { withEnquiry } from '@/conversation/proposals/enquiry/enquiryFace';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Enquiry = NonNullable<OpenProposal['enquiry']>;

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const base = { status: 'pending', requires_signature: false, created_at: '2026-11-08T09:00:00Z', room_id: 'r-7', turn_id: null } as const;
const customer = { id: 'person-1', name: 'Karel Novák', short_name: 'Novák', initial: 'N', name_forms: null, identifier: '+420 777 123 456' };
const site = { address: 'Dlouhá 12, Kolín', verified: false };
const full: Enquiry = { job_id: 'job-1', title: 'Koupelna', site, brief: { about: 'Chce obložit koupelnu, asi 12 m².', open: 'Čeká se na fotky od zákazníka.' }, company_brief: null };

const TITLE = 'Nová poptávka: Koupelna';
const ADDRESS = 'Dlouhá 12, Kolín (neověřená adresa)';
const NO_SITE = 'Adresa není';
const SOURCE = 'Podklad z rozhovoru';
const BRIEF = 'Chce obložit koupelnu, asi 12 m².\n\nCo je otevřené: Čeká se na fotky od zákazníka.';

/** Karta poptávky: oznámení s `payload.job_id`, obsah skládá výpis do `enquiry`. */
const enquiryCard = (enquiry: Enquiry, references: Partial<Pick<OpenProposal, 'customer' | 'appointments' | 'customer_message' | 'job_sites'>> = {}): OpenProposal => ({
  ...base,
  id: 'p-enquiry',
  type: 'notice',
  payload: { text: TITLE, job_id: enquiry.job_id },
  appointments: [],
  answer_options: [{ acknowledged: true }],
  free_text_field: null,
  customer,
  enquiry,
  ...references,
});

const appointment = { appointment_id: 'a-3', start: '2026-11-11T10:00:00+01:00', end: '2026-11-11T11:00:00+01:00', kind: 'survey', state: 'awaiting_tradesman', customer: 'Karel Novák', customer_short: 'Novák', job: 'Koupelna' } satisfies OpenProposal['appointments'][number];

/** Karta termínu, která kartu poptávky zastupuje. */
const appointmentCard = (enquiry: Enquiry): OpenProposal => ({
  ...base,
  id: 'p-request',
  type: 'question',
  payload: { kind: 'appointment_request', appointment_id: 'a-3', version: 1 },
  appointments: [appointment],
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
  free_text_field: 'text',
  customer,
  job_sites: [{ id: 'job-1', title: 'Koupelna', site }],
  enquiry,
});

const card = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) => (
  <ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />
);

const count = (texts: readonly unknown[], text: string) => texts.filter((each) => each === text).length;

it('karta poptávky řekne, kdo, kontakt, adresu a pod nimi zápis jako podklad z rozhovoru', async () => {
  const shown = await renderNative(card(enquiryCard(full)));
  const texts = textsOf(shown);

  expect(texts).toEqual(expect.arrayContaining([TITLE, 'Koupelna', 'Novák', '+420 777 123 456', ADDRESS, SOURCE, BRIEF]));
  expect(texts.indexOf(ADDRESS)).toBeLessThan(texts.indexOf(SOURCE));
  expect(texts.indexOf(SOURCE)).toBeLessThan(texts.indexOf(BRIEF));
});

it('čtečka přečte zákazníka s kontaktem jako jeden řádek a adresu jako druhý', async () => {
  const shown = await renderNative(card(enquiryCard(full)));

  expect(byLabel(shown, 'Novák, +420 777 123 456')).toBeDefined();
  expect(byLabel(shown, ADDRESS)).toBeDefined();
});

it('ťuknutí na adresu otevře mapu telefonu s adresou poptávky (#886)', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  setPlatform('android');
  const shown = await renderNative(card(enquiryCard(full)));

  await tap(buttonNamed(shown, ADDRESS));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('https://www.google.com/maps/search/?api=1&query=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
  // Čtečka se dozví, že ťuknutí otevře mapu; vpravo je šipka ven, ne šipka na detail.
  expect(buttonNamed(shown, ADDRESS)?.props.accessibilityHint).toBe('Otevře adresu v mapě');
  expect(byType(shown, 'Icon').map((icon) => icon.props.name)).toContain('openOutside');
  expect(byType(shown, 'Icon').map((icon) => icon.props.name)).not.toContain('chevron');
});

it('bez adresy řádek mapu neotevře: není to tlačítko', async () => {
  const shown = await renderNative(card(enquiryCard({ ...full, site: null })));

  expect(byLabel(shown, NO_SITE)?.props.accessibilityRole).toBeUndefined();
});

it('ťuknutí na „Dobře.“ vezme kartu poptávky na vědomí', async () => {
  const onChoose = vi.fn();
  const proposal = enquiryCard(full);
  const shown = await renderNative(card(proposal, onChoose));

  await tap(buttonNamed(shown, 'Dobře.'));

  expect(onChoose).toHaveBeenCalledWith(proposal, expect.objectContaining({ label: 'Dobře.' }));
});

it('bez adresy karta mezeru řekne, bez zápisu podklad nemá', async () => {
  const shown = await renderNative(card(enquiryCard({ ...full, site: null, brief: null })));

  expect(textsOf(shown)).toContain(NO_SITE);
  expect(textsOf(shown)).not.toContain(SOURCE);
});

it('zápis, ve kterém nic otevřeného není, má jen odstavec o tom, o co jde', async () => {
  const shown = await renderNative(card(enquiryCard({ ...full, brief: { about: 'Chce obložit koupelnu.', open: '' } })));

  expect(textsOf(shown)).toContain('Chce obložit koupelnu.');
  expect(textsOf(shown).filter((text) => typeof text === 'string' && text.includes('Co je otevřené'))).toEqual([]);
});

it('zákazník bez jména se ukáže kontaktem jednou, skryté číslo bez kontaktu', async () => {
  const nameless = await renderNative(card(enquiryCard(full, { customer: { ...customer, name: null, short_name: null } })));
  expect(count(textsOf(nameless), '+420 777 123 456')).toBe(1);
  await unmountAll();

  const { customer: _omitted, ...hidden } = enquiryCard(full);
  expect(textsOf(await renderNative(card(hidden)))).toContain('Skryté číslo');
});

it('karta se doplní na místě, když výpis přinese doplněnou poptávku', async () => {
  const shown = await renderNative(card(enquiryCard({ ...full, site: null, brief: null })));

  await rerenderNative(card(enquiryCard(full)));

  expect(textsOf(shown)).toEqual(expect.arrayContaining([ADDRESS, BRIEF]));
  expect(textsOf(shown)).not.toContain(NO_SITE);
  expect(count(textsOf(shown), TITLE)).toBe(1);
});

it('karta poptávky s termínem ve výpisu ho řekne mezi fakty', async () => {
  const shown = await renderNative(card(enquiryCard(full, { appointments: [{ ...appointment, state: 'awaiting_customer' }] })));

  expect(labelledOf(shown).filter((node) => String(node.props.accessibilityLabel).startsWith('Novák, Koupelna'))).toHaveLength(1);
});

it('karta termínu nese tytéž řádky a zápis, termín i adresu jen jednou', async () => {
  const shown = await renderNative(card(appointmentCard(full)));
  const texts = textsOf(shown);

  expect(texts).toEqual(expect.arrayContaining(['Žádost o termín', '+420 777 123 456', ADDRESS, SOURCE, BRIEF]));
  expect(texts.filter((text) => typeof text === 'string' && text.includes('Novák'))).toEqual(['Novák · Koupelna · zaměření']);
  expect(count(texts, ADDRESS)).toBe(1);
  expect(texts).not.toContain(`Koupelna: ${ADDRESS}`);
  expect(labelledOf(shown).filter((node) => String(node.props.accessibilityLabel).startsWith('Novák, Koupelna'))).toHaveLength(1);
});

it('karta termínu s poptávkou se dál potvrzuje', async () => {
  const onChoose = vi.fn();
  const proposal = appointmentCard(full);
  const shown = await renderNative(card(proposal, onChoose));

  await tap(buttonNamed(shown, 'Potvrdit'));

  expect(onChoose).toHaveBeenCalledWith(proposal, expect.objectContaining({ label: 'Potvrdit' }));
});

it('oznámení se zprávou zákazníka jmenuje zákazníka jednou, v hlavičce zprávy, a kontakt má v řádku', async () => {
  const message = { customer: 'Karel Novák', customer_short: 'Novák', text: 'Potřebuju obložit koupelnu.', truncated: false, channel: 'sms', received_at: '2026-11-08T10:02:00Z' };
  const texts = textsOf(await renderNative(card(enquiryCard(full, { customer_message: message }))));

  expect(texts.filter((text) => typeof text === 'string' && text.includes('Novák'))).toHaveLength(1);
  expect(count(texts, '+420 777 123 456')).toBe(1);
  expect(texts).toEqual(expect.arrayContaining([ADDRESS, BRIEF]));
});

it('zákazník bez jména se zprávou: kontakt z hlavičky zprávy se v řádku neopakuje', async () => {
  const message = { customer: null, text: 'Potřebuju obložit koupelnu.', truncated: false, channel: 'sms', received_at: '2026-11-08T10:02:00Z' };
  const texts = textsOf(await renderNative(card(enquiryCard(full, { customer: { ...customer, name: null, short_name: null }, customer_message: message }))));

  expect(texts.filter((text) => typeof text === 'string' && text.includes('+420 777 123 456'))).toHaveLength(1);
});

it('místo jiné zakázky z `job_sites` pod kartou zůstane, místo zakázky poptávky se neopakuje', async () => {
  const sites = [
    { id: 'job-1', title: 'Koupelna', site },
    { id: 'job-2', title: 'Kuchyň', site: { address: 'U Hřiště 3, Kutná Hora', verified: true } },
  ];
  const texts = textsOf(await renderNative(card(enquiryCard(full, { job_sites: sites }))));

  expect(texts).toContain('Kuchyň: U Hřiště 3, Kutná Hora');
  expect(texts).not.toContain(`Koupelna: ${ADDRESS}`);
  expect(count(texts, ADDRESS)).toBe(1);
});

it('věta i tichá varianta od modulu: text tiché varianty zůstane v kartě', () => {
  const face = withEnquiry({ sentence: 'Věta.', widget: { kind: 'quiet', content: { text: 'Tichý text.' } }, replies: [] }, enquiryCard(full));

  expect(face.sentence).toBe('Věta.');
  expect(face.widget).toMatchObject({ kind: 'card', content: { text: { body: 'Tichý text.' } } });
});

it('zákazník bez jména a bez zprávy s termínem: termín ho nejmenuje, řádek ho ukáže kontaktem jednou', async () => {
  const nameless = { customer: { ...customer, name: null, short_name: null }, appointments: [{ ...appointment, customer: null, customer_short: undefined, state: 'awaiting_customer' }] } satisfies Pick<OpenProposal, 'customer' | 'appointments'>;
  const shown = await renderNative(card(enquiryCard(full, nameless)));

  expect(byLabel(shown, '+420 777 123 456')).toBeDefined();
  expect(textsOf(shown).filter((text) => typeof text === 'string' && text.includes('+420 777 123 456'))).toHaveLength(1);
});
