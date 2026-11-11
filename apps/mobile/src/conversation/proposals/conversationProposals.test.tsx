import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { conversationProposals, faceOf, isKnownProposal, ProposalCard, type ProposalState } from './conversationProposals';
import { choicesFrom, type OpenProposal, type ProposalChoice, type ProposalFace } from './proposalModule';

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

  const face = faceOf(poll, null, { ...conversationProposals, poll: pollModule });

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

/** Termín z výpisu, jak ho posílá server: čas v pásmu firmy, krátké jméno jen když ho člověk má. */
const appointment = (appointment_id: string, customer: string | null, customer_short?: string, start = '2026-11-11T10:00:00+01:00', end = '2026-11-11T10:30:00+01:00') =>
  ({ appointment_id, start, end, kind: 'survey', state: 'awaiting_tradesman', customer, job: 'Kuchyně', ...(customer_short ? { customer_short } : {}) }) as OpenProposal['appointments'][number];

const spokenOf = (card: Awaited<ReturnType<typeof renderNative>>) => labelledOf(card).map((node) => node.props.accessibilityLabel);

/** Texty řádků karty srážky: bez věty, hlavičky, dlaždic („ST“, „11“) a tlačítek. */
const rowsOf = (card: Awaited<ReturnType<typeof renderNative>>) => {
  const texts = textsOf(card);

  return texts.slice(texts.indexOf('Čeká na tebe') + 1, texts.indexOf('Souhlasím')).filter((text) => !/^(\p{Lu}{2}|\d+)$/u.test(text));
};

/** Co čtečka řekne na řádcích s časem. */
const spokenRowsOf = (card: Awaited<ReturnType<typeof renderNative>>) => spokenOf(card).filter((label) => /od \d/.test(label));

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const request = (appointments: OpenProposal['appointments'], appointment_id = 'a'): OpenProposal => ({
  ...question({ kind: 'appointment_request', appointment_id, version: 1 }, ['confirm', 'propose', 'decline']),
  appointments,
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

const thursday = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T15:00:00+01:00' };

const collision = (kind: 'appointment_collision' | 'appointment_offer_collision', appointments: OpenProposal['appointments'], { appointment_id = 'later', kept_appointment_id = 'kept', alternatives = [thursday] } = {}): OpenProposal => ({
  ...question(
    { kind, appointment_id, version: 1, kept_appointment_id, kept_version: 1, alternatives },
    ['accept', 'decline'],
  ),
  appointments,
});

it.each([
  ['appointment_collision', 'Dva zákazníci chtějí stejný čas. Navrhuju ho nechat prvnímu a druhému nabídnout jiný.'],
  ['appointment_offer_collision', 'Zákazník chce čas, který jsi už nabídl někomu jinému. Navrhuju nechat platit tvoji nabídku a jemu nabídnout jiný.'],
] as const)('srážka %s řekne svou větu, oba termíny a jiný čas a přijetí je schválení', async (kind, sentence) => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await showCard(collision(kind, [appointment('later', 'Petr Dvořák', 'Dvořák'), appointment('kept', 'Jana Horáková', 'Horáková')]), onChoose);

  expect(textsOf(card)).toEqual(expect.arrayContaining([sentence, 'Stejný čas']));
  // Vždy nejdřív komu čas zůstane, bez ohledu na pořadí výpisu i druh srážky; vidět i pro čtečku.
  expect(rowsOf(card)).toEqual([
    'Čas zůstane',
    'Horáková · Kuchyně · zaměření',
    'st 11. 11. · 10:00–10:30',
    'Nabídnu jiný čas',
    'Dvořák · Kuchyně · zaměření',
    'st 11. 11. · 10:00–10:30',
    'Jiné časy',
    'čt 12. 11. · 14:00–15:00',
  ]);
  expect(spokenRowsOf(card)).toEqual([
    'Čas zůstane, Horáková, Kuchyně, zaměření, středa 11. listopadu, od 10:00 do 10:30',
    'Nabídnu jiný čas, Dvořák, Kuchyně, zaměření, středa 11. listopadu, od 10:00 do 10:30',
    'Jiné časy, čtvrtek 12. listopadu, od 14:00 do 15:00',
  ]);
  expect(buttonNamed(card, 'Rozhodnu sám.')).toBeDefined();
  await tap(buttonNamed(card, 'Souhlasím'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Souhlasím');
});

it.each([
  ['řemeslnice', 'female', 'jsi už nabídla', 'Rozhodnu sama.'],
  ['řemeslník', 'male', 'jsi už nabídl', 'Rozhodnu sám.'],
  ['účet bez rodu', null, 'jsi už nabídl', 'Rozhodnu sám.'],
] as const)('srážka mluví o tom, kdo čte, v rodě jeho účtu (#992): %s', async (_, reader, offered, decline) => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const proposal = collision('appointment_offer_collision', [appointment('later', 'Petr Dvořák', 'Dvořák'), appointment('kept', 'Jana Horáková', 'Horáková')]);

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} reader={reader} />);

  expect(textsOf(card)).toContain(`Zákazník chce čas, který ${offered} někomu jinému. Navrhuju nechat platit tvoji nabídku a jemu nabídnout jiný.`);
  await tap(buttonNamed(card, decline));
  expect(onChoose.mock.calls[0]?.[1].label).toBe(decline);
});

it('popisek patří k ID: když jeden termín chybí, ten druhý si nechá svou roli', async () => {
  const offeredOnly = await showCard(collision('appointment_collision', [appointment('later', 'Petr Dvořák', 'Dvořák')]));
  const keptOnly = await showCard(collision('appointment_collision', [appointment('kept', 'Jana Horáková', 'Horáková')]));

  expect(rowsOf(offeredOnly)).toEqual(['Nabídnu jiný čas', 'Dvořák · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30', 'Jiné časy', 'čt 12. 11. · 14:00–15:00']);
  expect(spokenRowsOf(offeredOnly)[0]).toBe('Nabídnu jiný čas, Dvořák, Kuchyně, zaměření, středa 11. listopadu, od 10:00 do 10:30');
  expect(rowsOf(keptOnly)).toEqual(['Čas zůstane', 'Horáková · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30', 'Jiné časy', 'čt 12. 11. · 14:00–15:00']);
});

it('když chybí oba termíny, zbude jen popisek časů a karta jde dál rozhodnout', async () => {
  const none = await showCard(collision('appointment_collision', []));

  expect(rowsOf(none)).toEqual(['Jiné časy', 'čt 12. 11. · 14:00–15:00']);
  expect(buttonNamed(none, 'Souhlasím')).toBeDefined();
});

it('bez jiných časů popisek „Jiné časy“ není; víc časů má popisek jen nad prvním, čtečka roli u každého', async () => {
  const without = await showCard(collision('appointment_collision', [], { alternatives: [] }));
  const two = await showCard(collision('appointment_collision', [], { alternatives: [{ starts_at: '2026-11-11T09:00:00+01:00', ends_at: '2026-11-11T10:00:00+01:00' }, thursday] }));

  expect(rowsOf(without)).toEqual([]);
  expect(rowsOf(two)).toEqual(['Jiné časy', 'st 11. 11. · 9:00–10:00', 'čt 12. 11. · 14:00–15:00']);
  expect(spokenRowsOf(two)).toEqual(['Jiné časy, středa 11. listopadu, od 9:00 do 10:00', 'Jiné časy, čtvrtek 12. listopadu, od 14:00 do 15:00']);
});

it('bez jiných časů řekne termín, který o čas přichází, jen „Uvolním termín“, vidět i pro čtečku, a věta se nemění', async () => {
  const card = await showCard(collision('appointment_collision', [appointment('later', 'Petr Dvořák', 'Dvořák'), appointment('kept', 'Jana Horáková', 'Horáková')], { alternatives: [] }));

  expect(rowsOf(card)).toEqual(['Čas zůstane', 'Horáková · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30', 'Uvolním termín', 'Dvořák · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30']);
  expect(spokenRowsOf(card)[1]).toBe('Uvolním termín, Dvořák, Kuchyně, zaměření, středa 11. listopadu, od 10:00 do 10:30');
  expect(textsOf(card)).toContain('Dva zákazníci chtějí stejný čas. Navrhuju ho nechat prvnímu a druhému nabídnout jiný.');
});

it('termín přes víc dní jiné časy neukáže ani s neprázdnými `alternatives` a řekne „Uvolním termín“, i když se ID liší velikostí písmen', async () => {
  const long = appointment('later', 'Petr Dvořák', 'Dvořák', '2026-11-11T08:00:00+01:00', '2026-11-20T15:00:00+01:00');
  const card = await showCard(collision('appointment_collision', [long], { appointment_id: 'LATER' }));

  expect(rowsOf(card)).toEqual(['Uvolním termín', 'Dvořák · Kuchyně · zaměření', 'st 11. 11. · 8:00 – pá 20. 11. 15:00']);
  expect(spokenRowsOf(card)).toEqual(['Uvolním termín, Dvořák, Kuchyně, zaměření, středa 11. listopadu, od 8:00 do pátku 20. listopadu 15:00']);
});

it('přes víc dní jen termín, kterému čas zůstane: jiné časy se ukážou a druhý termín řekne „Nabídnu jiný čas“', async () => {
  const kept = appointment('kept', 'Jana Horáková', 'Horáková', '2026-11-11T08:00:00+01:00', '2026-11-20T15:00:00+01:00');
  const card = await showCard(collision('appointment_collision', [kept, appointment('later', 'Petr Dvořák', 'Dvořák')]));

  expect(rowsOf(card)).toEqual(['Čas zůstane', 'Horáková · Kuchyně · zaměření', 'st 11. 11. · 8:00 – pá 20. 11. 15:00', 'Nabídnu jiný čas', 'Dvořák · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30', 'Jiné časy', 'čt 12. 11. · 14:00–15:00']);
});

it('srážka termínu sám se sebou dá jeden řádek, i když se ID liší velikostí písmen', async () => {
  const card = await showCard(collision('appointment_collision', [appointment('same', 'Jana Horáková', 'Horáková')], { appointment_id: 'SAME', kept_appointment_id: 'same', alternatives: [] }));

  expect(rowsOf(card)).toEqual(['Čas zůstane', 'Horáková · Kuchyně · zaměření', 'st 11. 11. · 10:00–10:30']);
});

it('příkaz bez věty složí větu aplikace; bez věty i známého příkazu se karta přeskočí', () => {
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm' } } }))?.sentence).toBe('Nevím, jestli zpráva došla. Poslat ji znovu?');
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm', reason: 'expired' } } }))?.sentence).toBe('Zpráva neodešla včas. Poslat ji i tak?');
  expect(faceOf(approval({ command: { type: 'neznamy', input: [] } }))).toBeNull();
});

it('neznámý příkaz s větou návrhu se ukáže jen s větou, bez obsahu', () => {
  const face = faceOf(approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }));

  expect(face?.sentence).toBe('Změnit cenu?');
  expect(labels(face)).toEqual({ approval: 'Schválit', replies: ['Ještě ne.'] });
});

it('nabídka zrušení přidá větu k té, kterou návrh už má', () => {
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true, status: 'cancel_offered' };

  expect(faceOf(proposal)?.note).toBe('Tohle se musí potvrdit podpisem v telefonu a ten aplikace zatím neumí. Čeká to na tebe už přes den. Mám to zrušit?');
});

it('vypnuté schválení ťuknutí nepustí', async () => {
  const onChoose = vi.fn();
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true };

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);
  await tap(buttonNamed(card, 'Schválit'));

  expect(onChoose).not.toHaveBeenCalled();
});

it('chyba volby se ukáže a čtečka ji ohlásí', async () => {
  const proposal = question({ kind: 'text', text: 'Dobře?', options: ['Jo.'] }, ['Jo.']);

  const card = await renderNative(<ProposalCard proposal={proposal} state={{ ...idle, failure: 'Nejde to.' }} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);

  expect(textsOf(card)).toContain('Nejde to.');
  expect(nativeSystem.announcements).toEqual(['Nejde to.']);
});
