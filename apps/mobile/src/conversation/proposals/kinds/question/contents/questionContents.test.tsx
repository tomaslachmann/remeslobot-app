import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { collisionResolution } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const question = (payload: Extract<OpenProposal, { type: 'question' }>['payload'], options: readonly string[], appointments: OpenProposal['appointments'] = []): OpenProposal => ({
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: null,
  id: 'p-1',
  type: 'question',
  payload,
  appointments,
  answer_options: options.map((option) => ({ option })),
});

const held = { appointment_id: 'a-1', start: '2026-11-10T10:00:00+01:00', end: '2026-11-10T10:30:00+01:00', kind: 'survey', state: 'awaiting_customer', customer: 'Jan Novák', customer_short: 'Novák', job: 'Koupelna' } as OpenProposal['appointments'][number];

const unconfirmed = (appointments: OpenProposal['appointments'] = [held]) => question({ kind: 'appointment_unconfirmed', appointment_id: 'a-1', version: 4 }, ['release', 'wait'], appointments);
const note = question({ kind: 'customer_note', text: 'Zvonit dvakrát, máme psa.' }, ['remember', 'discard']);
const weekend = question({ kind: 'weekend_reminders' }, ['allow', 'keep']);

const SENTENCE = {
  unconfirmed: 'Zákazník termín nepotvrdil. Uvolnit, nebo ještě počkat?',
  note: 'Zákazník chce, ať si tohle pamatuju. Zapamatovat, nebo zahodit?',
  weekend: 'Víkend máš v okně zpráv zakázaný. Platí to i pro připomínky termínů?',
};

const showCard = (proposal: OpenProposal, { state = idle, onChoose = () => undefined }: { state?: ProposalState; onChoose?: (proposal: OpenProposal, choice: ProposalChoice) => void } = {}) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const spokenOf = (card: Awaited<ReturnType<typeof showCard>>) => labelledOf(card).map((node) => node.props.accessibilityLabel);

it('nepotvrzený termín: nejdřív věta, pod ní karta s tím, kdo a kdy, pak Uvolnit a Ještě počkat', async () => {
  const card = await showCard(unconfirmed());
  const texts = textsOf(card);
  const place = (text: string) => texts.indexOf(text);

  expect(place(SENTENCE.unconfirmed)).toBeGreaterThan(-1);
  expect(place(SENTENCE.unconfirmed)).toBeLessThan(place('Nepotvrzený termín'));
  expect(place('Nepotvrzený termín')).toBeLessThan(place('Novák · Koupelna · zaměření'));
  expect(place('út 10. 11. · 10:00–10:30')).toBeLessThan(place('Uvolnit'));
  expect(place('Uvolnit')).toBeLessThan(place('Ještě počkat'));
  expect(spokenOf(card)).toContain('Novák, Koupelna, zaměření, úterý 10. listopadu, od 10:00 do 10:30');
  for (const label of ['Uvolnit', 'Ještě počkat']) expect(buttonNamed(card, label)?.props.accessibilityRole).toBe('button');
});

it.each([
  ['nepotvrzený termín', unconfirmed(), ['Uvolnit', 'Ještě počkat']],
  ['poznámka od zákazníka', note, ['Zapamatovat', 'Zahodit']],
])('%s: obě volby jsou rovnocenné odpovědi, žádná není hlavní schválení', (_, proposal, labels) => {
  const face = faceOf(proposal);

  expect(face?.approval).toBeUndefined();
  expect(face?.replies.map(({ label }) => label)).toEqual(labels);
});

it('nepotvrzený termín, který ve výpisu chybí, kartu neshodí a jde dál rozhodnout', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await showCard(unconfirmed([]), { onChoose });

  expect(textsOf(card)).toEqual(expect.arrayContaining([SENTENCE.unconfirmed, 'Nepotvrzený termín']));
  await tap(buttonNamed(card, 'Ještě počkat'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Ještě počkat');
});

it('během odesílání „Uvolnit“ nejde ťuknout na „Ještě počkat“ ani znovu na „Uvolnit“', async () => {
  const onChoose = vi.fn();

  const card = await showCard(unconfirmed(), { state: { ...idle, busy: 'Uvolnit' }, onChoose });
  await tap(buttonNamed(card, 'Ještě počkat'));
  await tap(buttonNamed(card, 'Uvolnit'));

  expect(onChoose).not.toHaveBeenCalled();
});

it('poznámka od zákazníka ukáže jeho slova doslova v uvozovkách v kartě pod větou a nad tlačítky', async () => {
  const card = await showCard(note);
  const texts = textsOf(card);

  expect(texts.indexOf(SENTENCE.note)).toBeGreaterThan(-1);
  expect(texts.indexOf(SENTENCE.note)).toBeLessThan(texts.indexOf('Od zákazníka'));
  expect(texts.indexOf('Od zákazníka')).toBeLessThan(texts.indexOf('„Zvonit dvakrát, máme psa.“'));
  expect(texts.indexOf('„Zvonit dvakrát, máme psa.“')).toBeLessThan(texts.indexOf('Zapamatovat'));
  expect(texts.indexOf('Zapamatovat')).toBeLessThan(texts.indexOf('Zahodit'));
});

it('otázka na víkendové připomínky je věta a dvě odpovědi, bez karty a možnosti se nepletou', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await showCard(weekend, { onChoose });

  expect(textsOf(card)).toEqual([SENTENCE.weekend, 'Připomínky dovolím.', 'Platí i pro ně.']);
  await tap(buttonNamed(card, 'Platí i pro ně.'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Platí i pro ně.');
});

it('zpráva z čísla v kontaktech: věta s číslem, co se s ní stane, a dvě rovnocenné odpovědi bez vlastních slov', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const contact: OpenProposal = { ...question({ kind: 'phone_contact', phone: '+420602111222' }, ['customer', 'private']), free_text_field: null };

  const card = await showCard(contact, { onChoose });

  expect(textsOf(card)).toEqual([
    'Z čísla +420 602 111 222 mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?',
    'Zprávu zatím nikdo nečetl ani na ni neodpověděl. Když je to zákazník, založím s ním rozhovor i s tou zprávou. Soukromou zprávu smažu a další z toho čísla už nepřijmu.',
    'Je to zákazník',
    'Je to soukromé',
  ]);
  expect(faceOf(contact)?.approval).toBeUndefined();
  await tap(buttonNamed(card, 'Je to soukromé'));
  expect(onChoose.mock.calls[0]?.[1].answer).toEqual({ option: 'private' });
});

it('zpráva kontaktní osoby: věta ze serveru a názvy zakázek jako rovnocenné odpovědi, vlastní slova ne', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const id = '00000000-0000-4000-8000-000000000001';
  const sentence = 'Jana Nováková píše: „Kdy přijedete?“ Je kontaktní osobou u zakázek „Koupelna Novák“ a „Podlaha Dvořák“. Které zakázky se to týká?';
  const jobs = ['Koupelna Novák', 'Podlaha Dvořák'].map((label) => ({ job_id: id, customer_id: id, label }));
  const contact: OpenProposal = {
    ...question({ kind: 'contact_job', text: sentence, question: 'Které zakázky se to týká?', message_id: id, contact_person_id: id, jobs }, ['Koupelna Novák', 'Podlaha Dvořák', 'O nic z toho nejde']),
    free_text_field: null,
  };

  const card = await showCard(contact, { onChoose });

  expect(textsOf(card)).toEqual([sentence, 'Koupelna Novák', 'Podlaha Dvořák', 'O nic z toho nejde']);
  expect(faceOf(contact)?.approval).toBeUndefined();
  await tap(buttonNamed(card, 'Podlaha Dvořák'));
  expect(onChoose.mock.calls[0]?.[1].answer).toEqual({ option: 'Podlaha Dvořák' });
});

it('řešení srážky od Báry: věta ze serveru a důvod, pod nimi Souhlasím a Nesouhlasím', async () => {
  const sentence = 'Čas ve středu 11. listopadu od 9:00 do 10:00 dostane Nováková. Druhý zákazník (Dvořák) o něj přijde. Nováková byla první.';
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await showCard(collisionResolution, { onChoose });

  expect(textsOf(card)).toEqual([sentence, 'Souhlasím', 'Nesouhlasím']);
  await tap(buttonNamed(card, 'Nesouhlasím'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Nesouhlasím');
});
