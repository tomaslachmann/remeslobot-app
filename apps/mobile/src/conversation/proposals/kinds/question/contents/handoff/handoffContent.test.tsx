import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../../../../../../testSupport/nativeMock';
import { buttonNamed, labelledOf, readableOf, renderNative, textsOf, unmountAll, visibleToReaderOf } from '../../../../../../testSupport/renderNative';
import { ProposalCard, type ProposalState } from '../../../../conversationProposals';
import type { CustomerMessage, OpenProposal } from '../../../../proposalModule';

vi.mock('react-native', async () => (await import('../../../../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../../../../testSupport/nativeMock')).svgMock);
vi.mock('../../../../../../ui/icon/Icon', async () => (await import('../../../../../../testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const SENTENCE = 'Tady si nevím rady a potřebuju tebe.';

/** Předání z výpisu; `customer_message` jen když ho server pošle (jinak pole chybí, není `null`). */
const handoff = (message?: CustomerMessage): OpenProposal => ({
  id: 'p-handoff',
  type: 'question',
  status: 'pending',
  payload: { kind: 'handoff', reason: 'retries_exhausted', after_input_id: 'i-1', last_input_id: 'i-2', pending_tools: [], customer_notified: true },
  appointments: [],
  answer_options: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
});

const showCard = (proposal: OpenProposal) => renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} />);

type Card = Awaited<ReturnType<typeof showCard>>;

/** Texty, ke kterým se čtečka dostane, v pořadí, v jakém je přečte. */
const readerTextsOf = (card: Card) => visibleToReaderOf(card).filter((node) => node.type === 'Text').flatMap((node) => node.children.filter((child) => typeof child === 'string'));

/** Prvek `Text`, který ukazuje přesně tento text. */
const textNode = (card: Card, text: string) => visibleToReaderOf(card).find((node) => node.type === 'Text' && node.children.includes(text));

it('předání se zprávou: pod větou karta se jménem zákazníka a jeho slovy, čtečka přečte obojí ve stejném pořadí', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie pod umyvadlem.', truncated: false }));

  expect(textsOf(card)).toEqual([SENTENCE, 'Horáková', 'Čeká na tebe', '„Kape mi baterie pod umyvadlem.“']);
  expect(readerTextsOf(card)).toEqual(expect.arrayContaining(['Horáková', '„Kape mi baterie pod umyvadlem.“']));
  expect(readerTextsOf(card).indexOf('Horáková')).toBeLessThan(readerTextsOf(card).indexOf('„Kape mi baterie pod umyvadlem.“'));
});

it('bez krátkého jména ukáže celé jméno tak, jak ho server poslal', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Dobrý den.', truncated: false }));

  expect(textsOf(card)).toContain('Jana Horáková');
});

it('zákazník bez jména: karta má obecný popisek místo jména, slova zůstanou', async () => {
  const card = await showCard(handoff({ customer: null, text: 'Kdy přijedete?', truncated: false }));

  expect(textsOf(card)).toEqual([SENTENCE, 'Od zákazníka', 'Čeká na tebe', '„Kdy přijedete?“']);
});

it.each(['', '  \n '])('prázdný text (%j): karta ukáže jen jméno, žádné prázdné uvozovky', async (text) => {
  const card = await showCard(handoff({ customer: 'Petr Dvořák', customer_short: 'Dvořák', text, truncated: false }));

  expect(textsOf(card)).toEqual([SENTENCE, 'Dvořák', 'Čeká na tebe']);
});

it('bez pole `customer_message` je předání jen obecná věta jako dřív, nic se neťuká', async () => {
  const card = await showCard(handoff());

  expect(textsOf(card)).toEqual([SENTENCE]);
  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'button')).toBe(false);
});

/** Zpráva uříznutá serverem na 500 znaků přesně za mezerou, jak ji pošle `customer_message`. */
const CUT = `${'Podlaha v chodbě se zvedá u dveří. '.repeat(14)}A taky ji `;

it('fixtura zkrácené zprávy má 500 znaků a řez končí mezerou', () => {
  expect(CUT).toHaveLength(500);
  expect(CUT.endsWith(' ')).toBe(true);
});

it('zkrácená zpráva: tři tečky hned za posledním slovem bez mezery z řezu, text se v kartě dál nezkracuje', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: CUT, truncated: true }));
  const quote = `„${'Podlaha v chodbě se zvedá u dveří. '.repeat(14)}A taky ji…“`;

  expect(textsOf(card)).toContain(quote);
  expect(textNode(card, quote)).toBeDefined();
  expect(textNode(card, quote)?.props.numberOfLines).toBeUndefined();
});

it('zkrácená zpráva: čtečka za citátem bez teček řekne, že je zkrácená a celá je v historii', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', customer_short: 'Horáková', text: 'Kape mi baterie a taky ', truncated: true }));

  expect(textNode(card, '„Kape mi baterie a taky…“')?.props.accessibilityLabel).toBe('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.');
  expect(readableOf(card).map((node) => node.props.accessibilityLabel)).toContain('„Kape mi baterie a taky“. Zpráva je zkrácená, celá je v historii.');
});

it('nezkrácená zpráva tři tečky nedostane a čtečka přečte jen citát, nic navíc', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Hotovo?', truncated: false }));

  expect(textsOf(card)).toContain('„Hotovo?“');
  expect(readerTextsOf(card)).toContain('„Hotovo?“');
  expect(labelledOf(card).some((node) => String(node.props.accessibilityLabel).includes('zkrácená'))).toBe(false);
});

it('slova zákazníka jsou jen text: hvězdičky ani adresa se nekreslí jako markdown ani odkaz', async () => {
  const words = '**Pozor** [klikni](https://example.cz) <b>hned</b>';
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: words, truncated: false }));

  expect(textsOf(card)).toContain(`„${words}“`);
  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'link')).toBe(false);
});

it('předání nemá tlačítka, odpovídá se vlastními slovy', async () => {
  const card = await showCard(handoff({ customer: 'Jana Horáková', text: 'Dobrý den.', truncated: false }));

  expect(visibleToReaderOf(card).some((node) => node.props.accessibilityRole === 'button')).toBe(false);
  expect(buttonNamed(card, 'Dobrý den.')).toBeUndefined();
});
