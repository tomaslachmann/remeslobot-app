import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DAY_PATH, entry, open, page, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationDay } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const TRACE = 'Staženo, nahrazeno novější otázkou.';
const DECIDED = 'Už vyřízeno.';
const NO_CONNECTION = 'Nepodařilo se spojit se serverem. Zkus to znovu.';

const question = (id: string, text: string, createdAt: string, supersedesId?: string) => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'text', text },
  answer_options: [{ option: 'Ano' }, { option: 'Ne' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: null,
  appointments: [],
  ...(supersedesId === undefined ? {} : { supersedes_id: supersedesId }),
});

const first = question('q1', 'Mám potvrdit pátek?', '2026-11-06T09:00:00Z');
const second = question('q2', 'Chce pondělí. Potvrdit?', '2026-11-06T09:05:00Z', 'q1');
const third = question('q3', 'Teď chce úterý. Potvrdit?', '2026-11-06T09:10:00Z', 'q2');

const item = (proposalId: string, successorId: string, supersededAt: string) => ({ proposal_id: proposalId, successor_id: successorId, superseded_at: supersededAt });
const firstReplaced = item('q1', 'q2', '2026-11-06T09:05:00Z');
const secondReplaced = item('q2', 'q3', '2026-11-06T09:10:00Z');

const said = (seq: number, author: 'tradesman' | 'assistant', text: string, createdAt: string) => ({ ...entry(seq, author, text), created_at: createdAt });

type DayReply = Partial<ConversationDay> | 'network' | Promise<Partial<ConversationDay>>;
type AnswerReply = { status: number; body: unknown } | 'network';

/** Rozhovor nad měnitelným výpisem a dnem: `world` je to, co server právě vrací. */
async function conversation(initial: { list?: unknown[]; day?: DayReply; answer?: AnswerReply | Promise<AnswerReply> } = {}) {
  const world = { list: initial.list ?? [], day: initial.day ?? ({} as DayReply), answer: initial.answer };
  const opened = await open(
    async (request) => {
      if (request.method === 'POST') return world.answer ?? { status: 200, body: {} };
      if (request.path.endsWith('/entries')) return { status: 200, body: { entries: [] } };
      const day = await world.day;
      if (day === 'network') return 'network';

      return { status: 200, body: page([], { changes: null, ...day }) };
    },
    () => ({ status: 200, body: { proposals: world.list } }),
  );
  const refresh = async () => {
    await act(async () => opened.client.invalidateQueries({ queryKey: ['proposals'] }));
    await settle();
  };

  return { ...opened, world, refresh, dayReads: () => requests(opened.server, 'GET', DAY_PATH).length };
}

const count = (screen: TestInstance, text: string) => textsOf(screen).filter((shown) => shown === text).length;

it('otázka zmizí a nástupce na ni ukazuje: stopa místo „Už vyřízeno.“, čtečka ji ohlásí a den se znovu nečte', async () => {
  const { screen, world, refresh, dayReads } = await conversation({ list: [first] });
  const before = dayReads();

  world.list = [second];
  await refresh();

  expect(count(screen, TRACE)).toBe(1);
  expect(textsOf(screen)).not.toContain(DECIDED);
  expect(nativeSystem.announcements).toContain(TRACE);
  expect(textsOf(screen)).toContain('Chce pondělí. Potvrdit?');
  expect(dayReads()).toBe(before);
});

it('po restartu má každá položka dne jednu stopu podle času nahrazení, bez karty a bez ohlášení', async () => {
  const entries = [said(1, 'tradesman', 'Ráno', '2026-11-06T08:00:00Z'), said(2, 'assistant', 'Poledne', '2026-11-06T12:00:00Z')];
  const { screen } = await conversation({ list: [], day: { entries, superseded_proposals: [firstReplaced, item('q7', 'q8', '2026-11-06T13:00:00Z')] } });

  const texts = textsOf(screen);
  expect(count(screen, TRACE)).toBe(2);
  expect(texts.indexOf('Ráno')).toBeLessThan(texts.indexOf(TRACE));
  expect(texts.indexOf(TRACE)).toBeLessThan(texts.indexOf('Poledne'));
  expect(texts.lastIndexOf(TRACE)).toBeGreaterThan(texts.indexOf('Poledne'));
  expect(textsOf(screen)).not.toContain('Mám potvrdit pátek?');
  expect(nativeSystem.announcements).not.toContain(TRACE);
});

it('stopa ze dne stojí nad nástupcem, který vznikl ve stejné chvíli', async () => {
  const { screen } = await conversation({ list: [second], day: { superseded_proposals: [firstReplaced] } });

  const texts = textsOf(screen);
  expect(texts.indexOf(TRACE)).toBeLessThan(texts.indexOf('Chce pondělí. Potvrdit?'));
});

it('stopa patří ke dni nahrazení: je ve starším dni, ne v dnešku', async () => {
  const older = page([said(1, 'tradesman', 'Včera', '2026-11-05T08:00:00Z')], { date: '2026-11-05', changes: null, superseded_proposals: [item('q1', 'q2', '2026-11-05T09:00:00Z')] });
  const today = page([said(2, 'tradesman', 'Dnes', '2026-11-06T08:00:00Z')], { changes: null, previous_day: { date: '2026-11-05', things: 1, line: 'Včera · 1 věc' } });
  const { screen } = await open((request) => ({ status: 200, body: request.query.date === '2026-11-05' ? older : today }));
  expect(textsOf(screen)).not.toContain(TRACE);

  await tap(screen.queryAll((node) => node.props.accessibilityRole === 'button' && textsOf(node).includes('Včera · 1 věc'))[0]);
  await settle();

  const texts = textsOf(screen);
  expect(count(screen, TRACE)).toBe(1);
  expect(texts.indexOf('Včera')).toBeLessThan(texts.indexOf(TRACE));
  expect(texts.indexOf(TRACE)).toBeLessThan(texts.indexOf('Dnes'));
});

it('stejná otázka ze zmizení i ze dne je jedna stopa, i když se den načte znovu', async () => {
  const { screen, world, refresh, client } = await conversation({ list: [first] });

  world.list = [second];
  world.day = { superseded_proposals: [firstReplaced] };
  await refresh();
  await act(async () => client.invalidateQueries({ queryKey: ['conversation'] }));
  await settle();

  expect(count(screen, TRACE)).toBe(1);
});

it('čekající otázka, kterou den už hlásí jako nahrazenou, je jen karta, dokud ji výpis nepustí', async () => {
  const { screen } = await conversation({ list: [first], day: { superseded_proposals: [firstReplaced] } });

  expect(textsOf(screen)).toContain('Mám potvrdit pátek?');
  expect(count(screen, TRACE)).toBe(0);
});

it('řetěz: na zmizelou otázku nikdo neukazuje, po načtení dneška je z ní stopa a nevyřízený článek má vlastní', async () => {
  const { screen, world, refresh, dayReads } = await conversation({ list: [first] });
  const before = dayReads();

  world.list = [third];
  world.day = { superseded_proposals: [firstReplaced, secondReplaced] };
  await refresh();

  expect(dayReads()).toBe(before + 1);
  expect(count(screen, TRACE)).toBe(2);
  expect(textsOf(screen)).not.toContain(DECIDED);
  expect(nativeSystem.announcements).not.toContain(DECIDED);
  expect(nativeSystem.announcements.filter((text) => text === TRACE)).toHaveLength(1);
});

it('„Už vyřízeno.“ až když otázka mezi nahrazenými dneška není', async () => {
  const { screen, world, refresh, dayReads } = await conversation({ list: [first] });
  const before = dayReads();

  world.list = [];
  await refresh();

  expect(dayReads()).toBe(before + 1);
  expect(count(screen, DECIDED)).toBe(1);
  expect(count(screen, TRACE)).toBe(0);
});

it('dnešek se nenačetl: nic se netvrdí, karta zůstává a s další obnovou výpisu je z ní stopa', async () => {
  const { screen, world, refresh } = await conversation({ list: [first] });

  world.list = [third];
  world.day = 'network';
  await refresh();

  expect(textsOf(screen)).not.toContain(DECIDED);
  expect(count(screen, TRACE)).toBe(0);
  expect(textsOf(screen)).toContain('Mám potvrdit pátek?');

  world.day = { superseded_proposals: [firstReplaced, secondReplaced] };
  await refresh();

  expect(textsOf(screen)).not.toContain(DECIDED);
  expect(textsOf(screen)).not.toContain('Mám potvrdit pátek?');
  expect(count(screen, TRACE)).toBe(2);
});

it('ťuknutí během načítání dneška: výsledek odpovědi nepřepíše to, co přijde ze dne', async () => {
  const { screen, world, refresh } = await conversation({ list: [first], answer: { status: 422, body: { code: 'already_decided', message: DECIDED, successor_id: 'q3' } } });
  let release: (day: Partial<ConversationDay>) => void = () => undefined;
  world.list = [third];
  world.day = new Promise((resolve) => {
    release = resolve;
  });
  await refresh();

  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  expect(count(screen, TRACE)).toBe(1);

  await act(async () => release({ superseded_proposals: [] }));
  await settle();

  expect(count(screen, TRACE)).toBe(1);
  expect(textsOf(screen)).not.toContain(DECIDED);
});

const heldReply = <Reply,>() => {
  let release: (reply: Reply) => void = () => undefined;
  const reply = new Promise<Reply>((resolve) => {
    release = resolve;
  });

  return {
    reply,
    release: async (value: Reply) => {
      await act(async () => release(value));
      await settle();
    },
  };
};

/** Otázka zmizela, dnešek se čte a mezitím běží odpověď z ťuknutí; čtení doběhne dřív než odpověď. */
async function dayReadBeforeAnswer() {
  const day = heldReply<Partial<ConversationDay>>();
  const answer = heldReply<AnswerReply>();
  const opened = await conversation({ list: [first], answer: answer.reply });
  opened.world.list = [third];
  opened.world.day = day.reply;
  await opened.refresh();
  await tap(buttonNamed(opened.screen, 'Ano'));
  await settle();
  await day.release({ superseded_proposals: [firstReplaced, secondReplaced] });

  return { ...opened, answer };
}

it('čtení dneška doběhne během odpovědi: nic se nemění, dokud odpověď běží', async () => {
  const { screen, answer } = await dayReadBeforeAnswer();

  expect(textsOf(screen)).toContain('Mám potvrdit pátek?');
  expect(nativeSystem.announcements).not.toContain(TRACE);

  await answer.release({ status: 200, body: {} });
});

it('čtení dneška, pak výpadek odpovědi: známe nahrazení, karta nezůstane živá a chyba se neukáže', async () => {
  const { screen, answer } = await dayReadBeforeAnswer();

  await answer.release('network');

  expect(textsOf(screen)).not.toContain('Mám potvrdit pátek?');
  expect(textsOf(screen)).not.toContain(NO_CONNECTION);
  expect(count(screen, TRACE)).toBe(2);
  expect(nativeSystem.announcements.filter((text) => text === TRACE)).toHaveLength(1);
});

it('čtení dneška, pak úspěšná odpověď: platí odpověď a čtečka řekne ji, ne stopu', async () => {
  const { screen, answer } = await dayReadBeforeAnswer();

  await answer.release({ status: 200, body: {} });

  expect(textsOf(screen)).toContain('Tvoje odpověď: Ano');
  expect(nativeSystem.announcements).toContain('Tvoje odpověď: Ano');
  expect(nativeSystem.announcements).not.toContain(TRACE);
});

it('výpis ukáže nástupce během odpovědi a odpověď vypadne: po přečtení dneška je z karty stopa', async () => {
  const answer = heldReply<AnswerReply>();
  const { screen, world, refresh } = await conversation({ list: [first], answer: answer.reply });

  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  world.list = [second];
  world.day = { superseded_proposals: [firstReplaced] };
  await refresh();
  await answer.release('network');

  expect(textsOf(screen)).not.toContain('Mám potvrdit pátek?');
  expect(textsOf(screen)).not.toContain(NO_CONNECTION);
  expect(count(screen, TRACE)).toBe(1);
  expect(textsOf(screen)).not.toContain(DECIDED);
});

it('otázka zmizí během odpovědi, ta vypadne a dnešek se nenačte: stopa přijde s další obnovou výpisu', async () => {
  const answer = heldReply<AnswerReply>();
  const { screen, world, refresh } = await conversation({ list: [first], answer: answer.reply });

  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  world.list = [second];
  world.day = 'network';
  await refresh();
  await answer.release('network');

  expect(textsOf(screen)).toContain(NO_CONNECTION);
  expect(count(screen, TRACE)).toBe(0);

  world.day = { superseded_proposals: [firstReplaced] };
  await refresh();

  expect(textsOf(screen)).not.toContain('Mám potvrdit pátek?');
  expect(count(screen, TRACE)).toBe(1);
});

it('otázka zmizí během odpovědi, ta vypadne a mezi nahrazenými není: karta zůstává s chybou, „Už vyřízeno.“ se neříká', async () => {
  const answer = heldReply<AnswerReply>();
  const { screen, world, refresh } = await conversation({ list: [first], answer: answer.reply });

  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  world.list = [];
  await refresh();
  await answer.release('network');

  expect(textsOf(screen)).toContain('Mám potvrdit pátek?');
  expect(textsOf(screen)).toContain(NO_CONNECTION);
  expect(textsOf(screen)).not.toContain(DECIDED);
});

it('odpověď vypadne a otázka ve výpisu zůstává: chyba na kartě a dnešek se znovu nečte', async () => {
  const answer = heldReply<AnswerReply>();
  const { screen, dayReads } = await conversation({ list: [first], answer: answer.reply });
  const before = dayReads();

  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  await answer.release('network');

  expect(textsOf(screen)).toContain('Mám potvrdit pátek?');
  expect(textsOf(screen)).toContain(NO_CONNECTION);
  expect(dayReads()).toBe(before);
});

it('pozdní ťuknutí po 422 se successor_id je jedna stopa i s položkou dne', async () => {
  const { screen, world, refresh, client } = await conversation({ list: [first], answer: { status: 422, body: { code: 'already_decided', message: DECIDED, successor_id: 'q2' } } });

  world.list = [second];
  await tap(buttonNamed(screen, 'Ano'));
  await settle();
  world.day = { superseded_proposals: [firstReplaced] };
  await refresh();
  await act(async () => client.invalidateQueries({ queryKey: ['conversation'] }));
  await settle();

  expect(count(screen, TRACE)).toBe(1);
  expect(textsOf(screen)).not.toContain(DECIDED);
});
