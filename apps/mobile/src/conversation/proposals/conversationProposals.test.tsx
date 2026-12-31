import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { conversationProposals, faceOf, isKnownProposal, ProposalCard, type ProposalState } from './conversationProposals';
import { choicesFrom, type OpenProposal, type ProposalChoice, type ProposalFace } from './proposalModule';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [] as OpenProposal['appointments'] } as const;

const question = (payload: Extract<OpenProposal, { type: 'question' }>['payload'], options: readonly string[]): OpenProposal => ({
  ...base,
  id: 'p-1',
  type: 'question',
  payload,
  answer_options: options.map((option) => ({ option })),
});
const approval = (payload: Extract<OpenProposal, { type: 'approval' }>['payload']): OpenProposal => ({ ...base, id: 'p-2', type: 'approval', payload, answer_options: [{ decision: 'approve' }, { decision: 'decline' }] });
const labels = (face: ProposalFace | null) => ({ approval: face?.approval?.label, replies: face?.replies.map(({ label }) => label) });

it('modul registrovaný jen v testu složí kartu a jádro se kvůli němu nemění', async () => {
  const poll = { ...base, id: 'p-poll', type: 'poll', payload: {}, answer_options: [{ vote: 'yes' }] } as unknown as OpenProposal;
  const pollModule = (proposal: OpenProposal): ProposalFace => ({ sentence: `Anketa ${proposal.id}`, replies: choicesFrom(proposal.answer_options, () => 'Ano').replies });

  const face = faceOf(poll, null, defaultAssistant, { ...conversationProposals, poll: pollModule });

  expect(face?.sentence).toBe('Anketa p-poll');
  expect(labels(face).replies).toEqual(['Ano']);
  expect(faceOf(poll)).toBeNull();
  expect(isKnownProposal(poll)).toBe(false);
});

it('možnost, kterou aplikace nezná (novější server), se neukáže', () => {
  const face = faceOf(question({ kind: 'appointment_request', appointment_id: 'a', version: 1 }, ['confirm', 'teleport']));

  expect(labels(face)).toEqual({ approval: 'Potvrdit', replies: [] });
});

it('otázka větou má pod sebou možnosti tak, jak je parťák napsal, a žádnou kartu', () => {
  const face = faceOf(question({ kind: 'text', text: 'Dám mu devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] }, ['V devět.', 'Ve čtyři.']));

  expect(face?.sentence).toBe('Dám mu devět, nebo čtyři?');
  expect(face?.widget).toBeUndefined();
  expect(labels(face)).toEqual({ approval: undefined, replies: ['V devět.', 'Ve čtyři.'] });
});

it('proč se Bára ptá, když se kříží dvě dohody, stojí za větou karty každého druhu, i když větu skládá aplikace', () => {
  const because = 'Ptám se, protože se tu kříží dvě naše dohody: „Zprávy zákazníkům sama nepiš.“ a „Ve všem jednej sama.“';
  const cards = [approval({ text: 'Můžu to poslat?', command: { type: 'customer_reply', input: {} } }), question({ kind: 'appointment_unconfirmed', appointment_id: 'a', version: 1 }, ['release'])];

  for (const card of cards) {
    const plain = faceOf(card)?.sentence;
    expect(plain).toBeTruthy();
    expect(faceOf({ ...card, asks_because: because })?.sentence).toBe(`${plain} ${because}`);
  }
});

/** Termín z výpisu, jak ho posílá server: čas v pásmu firmy, krátké jméno jen když ho člověk má. */
const appointment = (appointment_id: string, customer: string | null, customer_short?: string, start = '2026-11-11T10:00:00+01:00', end = '2026-11-11T10:30:00+01:00') =>
  ({ appointment_id, start, end, kind: 'survey', state: 'awaiting_tradesman', customer, job: 'Kuchyně', ...(customer_short ? { customer_short } : {}) }) as OpenProposal['appointments'][number];

const spokenOf = (card: Awaited<ReturnType<typeof renderNative>>) => labelledOf(card).map((node) => node.props.accessibilityLabel);

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const request = (appointments: OpenProposal['appointments'], appointment_id = 'a'): OpenProposal => ({
  ...question({ kind: 'appointment_request', appointment_id, version: 1 }, ['confirm', 'propose', 'decline']),
  appointments,
});

it('neznámý stav návrhu z novějšího serveru zachová kartu i volby bez nabídky zrušení', async () => {
  const pending = request([appointment('a', 'Eva Kučerová', 'Kučerová')]);
  // @ts-expect-error Stav mimo výčet může přijít jen po síti.
  const unknown: OpenProposal = { ...pending, status: 'future_status' };
  const card = await showCard(unknown);
  const original = await showCard(pending);

  expect(textsOf(card)).toEqual(textsOf(original));
  expect(spokenOf(card)).toEqual(spokenOf(original));
});

it('žádost o termín řekne kdo a kdy a čtečka to přečte ve stejném pořadí', async () => {
  const card = await showCard(request([appointment('a', 'Eva Kučerová', 'Kučerová')]));

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Kučerová · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30']));
  expect(spokenOf(card)).toContain('Kučerová, Kuchyně, zaměření, středa 11. listopadu, od 10:00 do 10:30');
});

it('bez krátkého jména ukáže celé a termín přes víc dnů i datum konce', async () => {
  const card = await showCard(request([appointment('a', 'Eva Kučerová', undefined, '2026-11-11T08:00:00+01:00', '2026-11-13T15:00:00+01:00')]));

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Eva Kučerová · Kuchyně · zaměření', 'st 11. 11. · 8:00 – pá 13. 11. 15:00']));
  expect(spokenOf(card)).toContain('Eva Kučerová, Kuchyně, zaměření, středa 11. listopadu, od 8:00 do pátku 13. listopadu 15:00');
});

it('termín delší než týden nevypadá jako dva dny: konec má celé datum', async () => {
  const card = await showCard(request([appointment('a', 'Eva Kučerová', 'Kučerová', '2026-11-11T08:00:00+01:00', '2026-11-20T15:00:00+01:00')]));

  expect(textsOf(card)).toContain('st 11. 11. · 8:00 – pá 20. 11. 15:00');
  expect(spokenOf(card)).toContain('Kučerová, Kuchyně, zaměření, středa 11. listopadu, od 8:00 do pátku 20. listopadu 15:00');
});

it('termín v jednom dni zůstane bez data konce a žádost popisek nemá', async () => {
  const card = await showCard(request([appointment('a', 'Eva Kučerová', 'Kučerová', '2026-11-10T09:00:00+01:00', '2026-11-10T10:00:00+01:00')]));

  expect(textsOf(card)).toContain('út 10. 11. · 9:00–10:00');
  expect(spokenOf(card)).toContain('Kučerová, Kuchyně, zaměření, úterý 10. listopadu, od 9:00 do 10:00');
});

it('ID v návrhu najde termín bez ohledu na velikost písmen', async () => {
  const card = await showCard(request([appointment('a', 'Eva Kučerová', 'Kučerová')]));
  const upper = await showCard(request([appointment('abc', 'Eva Kučerová', 'Kučerová')], 'ABC'));

  expect(textsOf(upper)).toEqual(textsOf(card));
});

it('zákazník bez jména nenechá prázdné místo a čas zůstane', async () => {
  const card = await showCard(request([appointment('a', null)]));

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Bez jména · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30']));
});

it('žádost, jejíž termín ve výpisu chybí, kartu neshodí a jde dál potvrdit', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await showCard(request([appointment('jiny', 'Cizí Termín', 'Cizí')]), onChoose);

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Zákazník chce termín. Potvrdíš mu ho?', 'V kalendáři podrženo jako návrh.']));
  expect(textsOf(card).join(' ')).not.toContain('Cizí');
  await tap(buttonNamed(card, 'Potvrdit'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Potvrdit');
});

it('příkaz bez věty složí větu aplikace; bez věty i známého příkazu se karta přeskočí', () => {
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm' } } }))?.sentence).toBe('Nevím, jestli zpráva došla. Poslat ji znovu?');
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm', reason: 'expired' } } }))?.sentence).toBe('Zpráva neodešla včas. Poslat ji i tak?');
  expect(faceOf(approval({ command: { type: 'neznamy', input: [] } }))).toBeNull();
});

it('poslat znovu s větou návrhu ukáže ji, ne větu aplikace: u původní nabídky by „neodešla včas“ nebyla pravda (#47)', () => {
  const text = 'Původní nabídku na 7 000 Kč (Jan Novák) zákazník nedostal. Mám mu ji poslat?';

  expect(faceOf(approval({ text, command: { type: 'resend_message', input: { message_id: 'm', reason: 'quote_not_awaiting' } } }))?.sentence).toBe(text);
});

it('neznámý příkaz s větou návrhu se ukáže jen s větou, bez obsahu', () => {
  const face = faceOf(approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }));

  expect(face?.sentence).toBe('Změnit cenu?');
  expect(labels(face)).toEqual({ approval: 'Schválit', replies: ['Ještě ne.'] });
});

it('nabídka zrušení přidá pod návrh s podpisem svou větu a schválení zůstane podepsané', () => {
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true, status: 'cancel_offered' };

  expect(faceOf(proposal)?.note).toBe('Čeká to na tebe už přes den. Mám to zrušit?');
  expect(faceOf(proposal)?.approval?.signed).toBe(true);
});

it('schválení s podpisem jde ťuknout a vybere podepsanou volbu; list a podpis řeší rozhovor', async () => {
  const onChoose = vi.fn();
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true };

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);
  await tap(buttonNamed(card, 'Schválit'));

  expect(textsOf(card)).not.toContain('Tohle se musí potvrdit podpisem v telefonu a ten aplikace zatím neumí.');
  expect(onChoose).toHaveBeenCalledWith(proposal, expect.objectContaining({ label: 'Schválit', signed: true }));
});

it('karta s podpisem volby „příště se neptat“ nenabídne, ani kdyby je výpis nesl', () => {
  const options: OpenProposal['answer_options'] = [{ decision: 'approve' }, { decision: 'approve', allow: { area: 'messages', for: 'everyone' } }];
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), answer_options: options };

  expect(faceOf(proposal)?.approval?.allowance?.choices).toHaveLength(1);
  expect(faceOf({ ...proposal, requires_signature: true })?.approval?.allowance).toBeUndefined();
});

it('podepsaná volba pošle odpověď s příznakem podpisu, odmítnutí bez něj', async () => {
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true };
  const face = faceOf(proposal);
  const sent: unknown[][] = [];
  const target = { answer: async (...args: unknown[]) => sent.push(args), confirmCancel: async () => undefined };
  await face?.approval?.send(target, { 'Idempotency-Key': 'k' });
  await face?.replies[0]?.send(target, { 'Idempotency-Key': 'k' });

  expect(sent).toEqual([
    [{ decision: 'approve' }, { 'Idempotency-Key': 'k' }, { signed: true }],
    [{ decision: 'decline' }, { 'Idempotency-Key': 'k' }],
  ]);
});

describe('karta dohody, která se kříží s jinou (#2470)', () => {
  const because = 'Chceš, abych ve všem jednala sama. Máme ale domluveno, že běžné zprávy zákazníkům sama nepíšu. Mám u běžných zpráv jednat sama, nebo se ptát dál?';
  const act = { decision: 'approve', crossings: [{ between: ['0', 'v1'], decision: 'act' }], basis: 'otisk' };
  const ask = { decision: 'approve', crossings: [{ between: ['0', 'v1'], decision: 'ask' }], basis: 'otisk' };
  const crossed: OpenProposal = {
    ...approval({ text: 'Mám se tím řídit? „Ve všem jednej sama.“ Platí pro: Jana Nováková.', command: { type: 'agree_rule', input: {} } }),
    asks_because: because,
    // Pořadí ze serveru: „Ptej se dál“ první, ať ho starší aplikace pošle pod svým „Schválit“. Hlavní tlačítko je i tak „Jednej sama“.
    answer_options: [ask, act, { decision: 'decline' }],
    requires_signature: true,
  };

  it('řekne střet za větou dohody a nabídne tři schválené volby, první v rodě parťáka', () => {
    const face = faceOf(crossed);

    expect(face?.sentence).toBe(`Mám se tím řídit? „Ve všem jednej sama.“ Platí pro: Jana Nováková. ${because}`);
    expect(labels(face)).toEqual({ approval: 'Jednej sama', replies: ['Ptej se dál', 'Zamítnout'] });
    expect(labels(faceOf(crossed, null, { ...defaultAssistant, gender: 'male' })).approval).toBe('Jednej sám');
  });

  it('oba souhlasy odejdou podepsané a přesně tak, jak přišly; zamítnutí bez podpisu', async () => {
    const face = faceOf(crossed);
    const sent: unknown[][] = [];
    const target = { answer: async (...args: unknown[]) => sent.push(args), confirmCancel: async () => undefined };
    for (const choice of [face?.approval, ...(face?.replies ?? [])]) await choice?.send(target, { 'Idempotency-Key': 'k' });

    expect(sent).toEqual([
      [act, { 'Idempotency-Key': 'k' }, { signed: true }],
      [ask, { 'Idempotency-Key': 'k' }, { signed: true }],
      [{ decision: 'decline' }, { 'Idempotency-Key': 'k' }],
    ]);
    // Podepsaná odpověď projde potvrzovacím listem jako hlavní tlačítko.
    expect(face?.replies.map((reply) => 'signed' in reply)).toEqual([true, false]);
  });

  it('volbu, kterou aplikace nezná, neukáže', () => {
    expect(labels(faceOf({ ...crossed, answer_options: [ask, { ...act, crossings: [{ between: ['0', 'v1'], decision: 'later' }] }, { decision: 'decline' }] }))).toEqual({ approval: undefined, replies: ['Ptej se dál', 'Zamítnout'] });
  });
});

it('chyba volby se ukáže a čtečka ji ohlásí', async () => {
  const proposal = question({ kind: 'text', text: 'Dobře?', options: ['Jo.'] }, ['Jo.']);

  const card = await renderNative(<ProposalCard proposal={proposal} state={{ ...idle, failure: 'Nejde to.' }} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);

  expect(textsOf(card)).toContain('Nejde to.');
  expect(nativeSystem.announcements).toEqual(['Nejde to.']);
});
