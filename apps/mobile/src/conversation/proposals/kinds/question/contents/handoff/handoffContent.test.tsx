import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState, type RoomOpening } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';
import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/** Neděle 8. 11. 2026 odpoledne v časovém pásmu telefonu. */
const NOW = new Date(2026, 10, 8, 16, 0);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(NOW);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const SENTENCE = 'Tady si nevím rady a potřebuju tebe.';

/** Okamžik ze serveru (UTC s mikrosekundami) pro čas telefonu; dnes v 11:02, když se nezadá jiný. */
const receivedAt = (at = new Date(2026, 10, 8, 11, 2)) => at.toISOString().replace('Z', '456Z');

/** Kanál a čas zprávy, jak je server posílá vždy. */
const received = { channel: 'sms', received_at: receivedAt() };

const STAMP = 'SMS dnes 11:02';

/** Téma a požadovaná sleva (server je posílá, jen když Bára předala tvrzením, #629) a jestli zákazník dostane šablonu předání. */
type Topic = Partial<Pick<QuestionPayloadOf<'handoff'>, 'topic_kind' | 'requested_discount_bp' | 'requested_discount_amount' | 'customer_notified' | 'payment'>>;

/** Předání z výpisu; `customer_message` jen když ho server pošle (jinak pole chybí, není `null`). Bez místnosti a tématu, pokud test neřekne jinak. */
const handoff = (message?: CustomerMessage, room: string | null = null, topic: Topic = {}): OpenProposal => ({
  id: 'p-handoff',
  type: 'question',
  status: 'pending',
  payload: { kind: 'handoff', reason: 'retries_exhausted', after_input_id: 'i-1', last_input_id: 'i-2', pending_tools: [], customer_notified: true, ...topic },
  appointments: [],
  answer_options: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: room,
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
});

const showCard = (proposal: OpenProposal, onOpenRoom: (roomId: string, opening?: RoomOpening) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={onOpenRoom} />);

type Card = Awaited<ReturnType<typeof showCard>>;

/** Texty, ke kterým se čtečka dostane, v pořadí, v jakém je přečte. */
const readerTextsOf = (card: Card) => visibleToReaderOf(card).filter((node) => node.type === 'Text').flatMap((node) => node.children.filter((child) => typeof child === 'string'));

/** Prvek `Text`, který ukazuje přesně tento text. */
const textNode = (card: Card, text: string) => visibleToReaderOf(card).find((node) => node.type === 'Text' && node.children.includes(text));

it('předání se zprávou: pod větou karta se jménem zákazníka a jeho slovy, čtečka přečte obojí ve stejném pořadí', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie pod umyvadlem.', truncated: false, ...received }));

  const title = `Horáková · ${STAMP}`;

  expect(textsOf(card)).toEqual([SENTENCE, title, '„Kape mi baterie pod umyvadlem.“']);
  expect(readerTextsOf(card)).toEqual(expect.arrayContaining([title, '„Kape mi baterie pod umyvadlem.“']));
  expect(readerTextsOf(card).indexOf(title)).toBeLessThan(readerTextsOf(card).indexOf('„Kape mi baterie pod umyvadlem.“'));
});

it('bez krátkého jména ukáže celé jméno tak, jak ho server poslal', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Dobrý den.', truncated: false, ...received }));

  expect(textsOf(card)).toContain(`Jana Horáková · ${STAMP}`);
});

it('zákazník bez jména: karta má obecný popisek místo jména, slova zůstanou', async () => {
  const card = await showCard(handoff({ customer: null, text: 'Kdy přijedete?', truncated: false, ...received }));

  expect(textsOf(card)).toEqual([SENTENCE, `Od zákazníka · ${STAMP}`, '„Kdy přijedete?“']);
});

it.each([
  ['jen s identifikátorem řekne číslo jako poznámka', { id: 'person-1', name: null, short_name: null, initial: null, name_forms: null, identifier: '+420777123456' }, '+420777123456'],
  ['ze skrytého čísla řekne skryté číslo', undefined, 'Skryté číslo'],
])('zákazník bez jména %s, tentýž popisek jako na sousední kartě', async (_case, customer, who) => {
  const proposal = handoff({ customer: null, text: 'Kdy přijedete?', truncated: false, ...received }, 'r-1');
  const card = await showCard({ ...proposal, ...(customer ? { customer } : {}) });

  expect(textsOf(card)).toEqual([SENTENCE, `${who} · ${STAMP}`, '„Kdy přijedete?“', 'Napíšu sám', 'Otevřít místnost']);
});

it('jméno ze zprávy má přednost před zákazníkem místnosti', async () => {
  const proposal = handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kdy přijedete?', truncated: false, ...received }, 'r-1');
  const card = await showCard({ ...proposal, customer: { id: 'person-2', name: 'Petr Novák', short_name: 'Novák', initial: 'N', name_forms: null, identifier: '+420777123456' } });

  expect(textsOf(card)).toContain(`Horáková · ${STAMP}`);
  expect(textsOf(card)).not.toContain(`Novák · ${STAMP}`);
});

it.each(['', '  \n '])('prázdný text (%j): karta ukáže jen hlavičku, žádné prázdné uvozovky', async (text) => {
  const card = await showCard(handoff({ customer: 'Petr Dvořák', customer_short: 'Dvořák', text, truncated: false, ...received }));

  expect(textsOf(card)).toEqual([SENTENCE, `Dvořák · ${STAMP}`]);
});

it('bez pole `customer_message` je předání jen obecná věta jako dřív, nic se neťuká', async () => {
  const card = await showCard(handoff());

  expect(textsOf(card)).toEqual([SENTENCE]);
  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'button')).toBe(false);
});

it.each([
  ['dnešní', new Date(2026, 10, 8, 7, 30), 'SMS dnes 7:30'],
  ['včerejší zkratkou dne jako v historii místnosti', new Date(2026, 10, 7, 21, 5), 'SMS so 21:05'],
  ['starší než týden datem', new Date(2026, 9, 29, 9, 38), 'SMS 29. 10. 9:38'],
])('čas zprávy: %s', async (_case, at, stamp) => {
  const card = await showCard(handoff({ customer: 'Petr Novák', customer_short: 'Novák', text: 'Dobrý den.', truncated: false, channel: 'sms', received_at: receivedAt(at) }));

  expect(textsOf(card)).toContain(`Novák · ${stamp}`);
});

it.each([
  ['storefront', 'výloha'],
  ['email', 'e-mail'],
  ['phone', 'telefon'],
])('kanál %s má stejné slovo jako v historii místnosti', async (channel, word) => {
  const card = await showCard(handoff({ customer: 'Petr Novák', customer_short: 'Novák', text: 'Dobrý den.', truncated: false, ...received, channel }));

  expect(textsOf(card)).toContain(`Novák · ${word} dnes 11:02`);
});

it('kanál, který aplikace nezná: karta ukáže jen čas, nic nespadne', async () => {
  const card = await showCard(handoff({ customer: 'Petr Novák', customer_short: 'Novák', text: 'Dobrý den.', truncated: false, ...received, channel: 'holub' }));

  expect(textsOf(card)).toContain('Novák · dnes 11:02');
  expect(textNode(card, 'Novák · dnes 11:02')?.props.accessibilityLabel).toBe('Novák, dnes 11:02');
});

it('čtečka přečte kdo, kanál a kdy ve stejném pořadí jako oko, bez tečky mezi nimi', async () => {
  const card = await showCard(handoff({ customer: 'Petr Novák', customer_short: 'Novák', text: 'Dobrý den.', truncated: false, ...received }));

  expect(textNode(card, `Novák · ${STAMP}`)?.props.accessibilityLabel).toBe('Novák, SMS, dnes 11:02');
});

/** Zpráva uříznutá serverem na 500 znaků přesně za mezerou, jak ji pošle `customer_message`. */
const CUT = `${'Podlaha v chodbě se zvedá u dveří. '.repeat(14)}A taky ji `;

it('fixtura zkrácené zprávy má 500 znaků a řez končí mezerou', () => {
  expect(CUT).toHaveLength(500);
  expect(CUT.endsWith(' ')).toBe(true);
});

it('zkrácená zpráva: tři tečky hned za posledním slovem bez mezery z řezu, text se v kartě dál nezkracuje', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: CUT, truncated: true, ...received }));
  const quote = `„${'Podlaha v chodbě se zvedá u dveří. '.repeat(14)}A taky ji…“`;

  expect(textsOf(card)).toContain(quote);
  expect(textNode(card, quote)).toBeDefined();
  expect(textNode(card, quote)?.props.numberOfLines).toBeUndefined();
});

it('zkrácená zpráva: čtečka za citátem bez teček řekne, že je zkrácená a celá je v historii', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie a taky ', truncated: true, ...received }));

  expect(textNode(card, '„Kape mi baterie a taky…“')?.props.accessibilityLabel).toBe('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.');
  expect(readableOf(card).map((node) => node.props.accessibilityLabel)).toContain('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.');
});

it('nezkrácená zpráva tři tečky nedostane a čtečka přečte jen citát, nic navíc', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Hotovo?', truncated: false, ...received }));

  expect(textsOf(card)).toContain('„Hotovo?“');
  expect(readerTextsOf(card)).toContain('„Hotovo?“');
  expect(labelledOf(card).some((node) => String(node.props.accessibilityLabel).includes('zkrácená'))).toBe(false);
});

it('slova zákazníka jsou jen text: hvězdičky ani adresa se nekreslí jako markdown ani odkaz', async () => {
  const words = '**Pozor** [klikni](https://example.cz) <b>hned</b>';
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: words, truncated: false, ...received }));

  expect(textsOf(card)).toContain(`„${words}“`);
  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'link')).toBe(false);
});

it('předání nemá tlačítka odpovědi, odpovídá se vlastními slovy', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Dobrý den.', truncated: false, ...received }));

  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'button')).toBe(false);
  expect(buttonNamed(card, 'Dobrý den.')).toBeUndefined();
});

it('zkrácená zpráva vede do místnosti, kde je celá; čtečka větu o historii řekne dřív, než volba přijde na řadu', async () => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie a taky ', truncated: true, ...received }, 'r-1'), onOpenRoom);
  const heard = visibleToReaderOf(card).map((node) => node.props.accessibilityLabel);

  expect(heard).toContain('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.');
  expect(heard).toContain('Otevřít místnost');
  expect(heard.indexOf('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.')).toBeLessThan(heard.indexOf('Otevřít místnost'));
  await tap(buttonNamed(card, 'Otevřít místnost'));

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-1');
});

it('předání se zprávou zákazníka má „Napíšu sám“ před volbou místnosti: otevře tu místnost k psaní a čtečce řekne, co udělá', async () => {
  const onOpenRoom = vi.fn<(roomId: string, opening?: RoomOpening) => void>();
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kdy přijedete?', truncated: false, ...received }, 'r-1'), onOpenRoom);
  const write = buttonNamed(card, 'Napíšu sám');

  expect(visibleToReaderOf(card).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel)).toEqual(['Napíšu sám', 'Otevřít místnost']);
  expect(write?.props.accessibilityHint).toBe('Otevře místnost rovnou s psaním. Na kartu tím neodpovíš.');
  expect(write?.props.accessibilityState.disabled).toBe(false);
  await tap(write);

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-1', { writing: true });
});

it('předání se zprávou, ale bez místnosti „Napíšu sám“ nemá: není kam psát', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Kdy přijedete?', truncated: false, ...received }, null));

  expect(buttonNamed(card, 'Napíšu sám')).toBeUndefined();
});

it('předání z místnosti bez karty kdo a co chtěl volbu má taky, jediné tlačítko je ona', async () => {
  const card = await showCard(handoff(undefined, 'r-1'));

  expect(textsOf(card)).toEqual([SENTENCE, 'Otevřít místnost']);
  expect(visibleToReaderOf(card).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel)).toEqual(['Otevřít místnost']);
});

const about = (topic: Topic) => showCard(handoff(undefined, null, topic));

it.each([
  ['celá procenta', 2000, 'Zákazník chce slevu 20\u00a0%. Dáš mu ji?'],
  ['půl procenta s desetinnou čárkou', 1250, 'Zákazník chce slevu 12,5\u00a0%. Dáš mu ji?'],
  ['setiny procenta', 1234, 'Zákazník chce slevu 12,34\u00a0%. Dáš mu ji?'],
  ['nejmenší sleva', 1, 'Zákazník chce slevu 0,01\u00a0%. Dáš mu ji?'],
  ['nejvyšší sleva', 10000, 'Zákazník chce slevu 100\u00a0%. Dáš mu ji?'],
])('sleva s výší, %s: věta řekne požadovanou výši česky', async (_case, requested_discount_bp, sentence) => {
  const card = await about({ topic_kind: 'discount', requested_discount_bp });

  expect(textsOf(card)).toEqual([sentence]);
});

it.each([
  ['celé koruny', 50000, 'Zákazník chce slevu 500\u00a0Kč. Dáš mu ji?'],
  ['tisíce a haléře', 123450, 'Zákazník chce slevu 1\u00a0234,50\u00a0Kč. Dáš mu ji?'],
])('sleva v korunách, %s: věta řekne požadovanou částku', async (_case, requested_discount_amount, sentence) => {
  const card = await about({ topic_kind: 'discount', requested_discount_bp: null, requested_discount_amount });

  expect(textsOf(card)).toEqual([sentence]);
});

it.each([
  ['výše je `null`', { topic_kind: 'discount', requested_discount_bp: null }],
  ['výše chybí', { topic_kind: 'discount' }],
] as const)('sleva bez výše (%s): věta o slevě bez čísla', async (_case, topic) => {
  const card = await about(topic);

  expect(textsOf(card)).toEqual(['Zákazník chce slevu. Dáš mu ji?']);
});

it.each([
  ['complaint', 'Zákazník si stěžuje. Tady potřebuju tebe.'],
  ['work_date', 'Zákazník řeší termín práce. Tady potřebuju tebe.'],
  ['other', SENTENCE],
] as const)('téma %s má svou větu', async (topic_kind, sentence) => {
  const card = await about({ topic_kind });

  expect(textsOf(card)).toEqual([sentence]);
});

it('platba s jednou nezaplacenou fakturou říká číslo a zbytek, volby ze serveru jsou tlačítka (#1522)', async () => {
  const invoice = { document_id: 'd-1', number: '2026000015', outstanding: 1240000, currency: 'CZK' };
  const proposal = handoff(undefined, null, { topic_kind: 'payment', payment: { invoice } });
  const choices = ['Zaplatil', 'Nezaplatil, připomeň', 'Zatím nepřipomínat'];
  const card = await showCard({ ...proposal, answer_options: choices.map((option) => ({ option })) });

  expect(textsOf(card)).toContain('Zákazník se ozval k platbě faktury 2026000015, zbývá 12\u00a0400\u00a0Kč. Zaplatil?');
  choices.forEach((choice) => expect(buttonNamed(card, choice)).toBeTruthy());
});

it('platba bez faktury na kartě má větu bez čísla a částky', async () => {
  const card = await about({ topic_kind: 'payment', payment: { invoice: null } });

  expect(textsOf(card)).toEqual(['Zákazník se ozval k platbě. Zaplatil?']);
});

it('výše slevy patří jen ke slevě: u stížnosti se číslo neukáže', async () => {
  const card = await about({ topic_kind: 'complaint', requested_discount_bp: 2000 });

  expect(textsOf(card)).toEqual(['Zákazník si stěžuje. Tady potřebuju tebe.']);
});

it('bez tématu zůstane obecná věta, i když výše přišla', async () => {
  const card = await about({ requested_discount_bp: 2000 });

  expect(textsOf(card)).toEqual([SENTENCE]);
});

it('téma, které aplikace nezná: obecná věta, nic nespadne', async () => {
  const card = await about({ topic_kind: 'holub' as never });

  expect(textsOf(card)).toEqual([SENTENCE]);
});

it('poslední zpráva nic neříká: o slevě mluví věta a pod ní zůstane karta se slovy zákazníka', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'díky', truncated: false, ...received }, null, { topic_kind: 'discount', requested_discount_bp: 2000 }));

  expect(textsOf(card)).toEqual(['Zákazník chce slevu 20\u00a0%. Dáš mu ji?', `Horáková · ${STAMP}`, '„díky“']);
});

const WITHOUT_REPLY = 'Na tohle ode mě zákazník zatím odpověď nemá.';

const words = { customer: 'Jana Horáková', customer_short: 'Horáková', text: 'díky', truncated: false, ...received };

/** Předání z místnosti, kde zákazník k předané věci nedostane šablonu předání. */
const withoutReply = (topic: Topic = {}, message?: CustomerMessage) => handoff(message, 'r-1', { customer_notified: false, ...topic });

it.each<[string, Topic, string]>([
  ['bez tématu', {}, SENTENCE],
  ['sleva s výší', { topic_kind: 'discount', requested_discount_bp: 2000 }, 'Zákazník chce slevu 20\u00a0%. Dáš mu ji?'],
  ['sleva bez výše', { topic_kind: 'discount', requested_discount_bp: null }, 'Zákazník chce slevu. Dáš mu ji?'],
  ['stížnost', { topic_kind: 'complaint' }, 'Zákazník si stěžuje. Tady potřebuju tebe.'],
  ['termín práce', { topic_kind: 'work_date' }, 'Zákazník řeší termín práce. Tady potřebuju tebe.'],
  ['jiné téma', { topic_kind: 'other' }, SENTENCE],
  ['téma, které aplikace nezná', { topic_kind: 'holub' as never }, SENTENCE],
])('šablona předání nepřijde, %s: věta tématu zůstane a pod ní řekne, že na tuhle věc zákazník odpověď nemá', async (_case, topic, sentence) => {
  const card = await showCard(withoutReply(topic));

  expect(textsOf(card)).toEqual([sentence, WITHOUT_REPLY, 'Otevřít místnost']);
});

it.each<[string, Topic]>([
  ['bez tématu', {}],
  ['sleva', { topic_kind: 'discount', requested_discount_bp: 2000 }],
  ['stížnost', { topic_kind: 'complaint' }],
])('zákazník dostal šablonu, %s: věta navíc není', async (_case, topic) => {
  const card = await showCard(handoff(undefined, 'r-1', { customer_notified: true, ...topic }));

  expect(textsOf(card)).not.toContain(WITHOUT_REPLY);
});

it.each<[string, Topic]>([
  ['bez tématu', {}],
  ['sleva', { topic_kind: 'discount', requested_discount_bp: 2000 }],
])('příznak v návrhu chybí, %s: karta nic netvrdí', async (_case, topic) => {
  const proposal = handoff(undefined, 'r-1', topic);
  const { customer_notified: _dropped, ...payload } = proposal.payload as QuestionPayloadOf<'handoff'>;
  const card = await showCard({ ...proposal, payload } as never);

  expect(textsOf(card)).not.toContain(WITHOUT_REPLY);
});

it('návrh bez místnosti se žádného zákazníka netýká: věta navíc není ani s příznakem `false`', async () => {
  const card = await showCard(handoff(undefined, null, { customer_notified: false }));

  expect(textsOf(card)).toEqual([SENTENCE]);
});

it('se zprávou zákazníka: oko i čtečka jdou stejně, věta, zákazník bez odpovědi, kdo a co chtěl, místnost', async () => {
  const card = await showCard(withoutReply({ topic_kind: 'discount', requested_discount_bp: 2000 }, words));
  const seen = ['Zákazník chce slevu 20\u00a0%. Dáš mu ji?', WITHOUT_REPLY, `Horáková · ${STAMP}`, '„díky“', 'Napíšu sám', 'Otevřít místnost'];

  expect(textsOf(card)).toEqual(seen);
  expect(readerTextsOf(card).filter((text) => seen.slice(1, 4).includes(text))).toEqual(seen.slice(1, 4));
});

it('z karty bez odpovědi se jde do místnosti podle `room_id` a nic se neodpovídá', async () => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const card = await showCard(withoutReply(), onOpenRoom);

  expect(visibleToReaderOf(card).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel)).toEqual(['Otevřít místnost']);
  await tap(buttonNamed(card, 'Otevřít místnost'));

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-1');
});

it('po lhůtě se nabídka zrušení přidá za větu o zákazníkovi, ani jedna se neztratí', async () => {
  const card = await showCard({ ...withoutReply(), status: 'cancel_offered' });

  expect(textsOf(card)).toContain(`${WITHOUT_REPLY} Čeká to na tebe už přes den. Mám to zrušit?`);
});

/** Možnosti s částkou, které server složí u slevy z odeslané nabídky (#64). */
const DISCOUNT_OPTIONS = ['Po slevě 10 %: 6 300 Kč', 'Po slevě 5 %: 6 650 Kč', 'Bez slevy: 7 000 Kč'];

/** Předání slevy 10 % z nabídky se zprávou zákazníka a s možnostmi ze serveru. */
const discountHandoff = (): OpenProposal => ({
  ...handoff({ customer: 'Jana Horáková', text: 'Dáte mi 10 %?', truncated: false, ...received }, 'room-1', { topic_kind: 'discount', requested_discount_bp: 1000 }),
  answer_options: DISCOUNT_OPTIONS.map((option) => ({ option })),
});

const showChoosing = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void, state: ProposalState = idle) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

it('sleva z nabídky: možnosti s částkou jsou tlačítka se stejným popiskem a čtečka je přečte v pořadí ze serveru', async () => {
  const card = await showChoosing(discountHandoff(), () => undefined);
  const heard = visibleToReaderOf(card).map((node) => node.props.accessibilityLabel);

  expect(textsOf(card)[0]).toContain('Zákazník chce slevu 10');
  for (const option of DISCOUNT_OPTIONS) {
    expect(buttonNamed(card, option)).toBeDefined();
  }
  expect(heard.filter((label) => DISCOUNT_OPTIONS.includes(label))).toEqual(DISCOUNT_OPTIONS);
});

it('ťuknutí na možnost s částkou ji vybere jako odpověď', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await showChoosing(discountHandoff(), onChoose);

  await tap(buttonNamed(card, 'Po slevě 5 %: 6 650 Kč'));

  expect(onChoose).toHaveBeenCalledTimes(1);
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Po slevě 5 %: 6 650 Kč');
});

it('během odesílání jedné možnosti nejde ťuknout na jinou ani znovu na ni', async () => {
  const onChoose = vi.fn();
  const card = await showChoosing(discountHandoff(), onChoose, { ...idle, busy: 'Bez slevy: 7 000 Kč' });

  await tap(buttonNamed(card, 'Po slevě 10 %: 6 300 Kč'));
  await tap(buttonNamed(card, 'Bez slevy: 7 000 Kč'));

  expect(onChoose).not.toHaveBeenCalled();
});
