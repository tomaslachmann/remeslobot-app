import { expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, visibleToReaderOf } from '@/testSupport/renderNative';
import {
  bathroom,
  choose,
  floor,
  fullPage,
  heardMessages,
  history,
  horakova,
  layOut,
  message,
  messageRequests,
  openRoom as open,
  radio,
  room,
  roomId,
  scrollTo,
  serveRoom as serve,
  setUpRoomScreen,
  settle,
} from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

it('pod lištou „nejsi online“ klávesnice počítá s odsunem obrazovky', async () => {
  nativeSystem.screenTop = 46;
  serve();
  const screen = await open();

  expect(byType(screen, 'KeyboardAvoidingView')[0]?.props.keyboardVerticalOffset).toBe(46);
});

it('u každé zprávy je vidět autor a kanál a čtečka je přečte se zprávou', async () => {
  serve();
  const screen = await open();

  expect(heardMessages(screen)).toEqual([
    'Horáková, výloha, út 9:38: Dobrý den, šedý vinyl by šel i do chodby?',
    'Bára, AI za tebe, výloha, út 9:41: Chodbu pan Hájek doměří v sobotu.',
    'Ty osobně, SMS, út 12:10: V sobotu jsem tam v 8.',
    'Horáková, e-mail, dnes 15:20: A dala by se udělat i dlažba v koupelně?',
  ]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Jana Horáková', 'Horáková', 'výloha', 'Bára · AI za tebe', 'Ty osobně', 'SMS', 'e-mail', 'dnes 15:20']));
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(['storefront', 'storefront', 'chatText', 'chatText', 'arrowUp']);
});

it('místnost s Janou Horákovou ukáže v hlavičce celé jméno, v avataru H a nad zprávou Horáková (17a)', async () => {
  serve();
  const screen = await open();

  const header = visibleToReaderOf(screen).find((node) => node.props.accessibilityRole === 'header');

  expect(header?.props.accessibilityLabel).toBe('Jana Horáková, Místnost · Horáková vidí tvoje i Bářiny zprávy');
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Jana Horáková', 'H', 'Horáková', 'Místnost · Horáková vidí tvoje i Bářiny zprávy']));
  expect(heardMessages(screen)[0]).toBe('Horáková, výloha, út 9:38: Dobrý den, šedý vinyl by šel i do chodby?');
});

it('člověk bez tvarů od modelu se ukáže svým jménem a iniciálu si aplikace neodvodí', async () => {
  const { services } = fakeServices((request) =>
    request.path.endsWith('/messages')
      ? { status: 200, body: { messages: [{ ...message('customer', 'sms', 'Dobrý den.', [4, 10, 5]), author_short_name: null }] } }
      : { status: 200, body: { id: roomId, person: { id: horakova, name: 'Jana Horáková', short_name: null, initial: null, name_forms: null, identifier: '+420 777 123 456' }, jobs: [], channels: ['sms'], reply_channel: 'sms' } },
  );
  provideServices(services);
  const screen = await open();

  expect(heardMessages(screen)).toEqual(['Jana Horáková, SMS, dnes 10:05: Dobrý den.']);
  expect(textsOf(screen)).toContain('Místnost · Jana Horáková vidí tvoje i Bářiny zprávy');
  const avatars = byType(screen, 'View').filter((node) => node.props.accessibilityRole === 'image' && node.props.accessibilityLabel === 'Jana Horáková');
  expect(avatars.length).toBeGreaterThan(0);
  expect(avatars.flatMap(textsOf).join('')).toBe('');
});

it('člověk bez jména se ukáže identifikátorem, ne „Bez jména“', async () => {
  const { services } = fakeServices((request) =>
    request.path.endsWith('/messages')
      ? { status: 200, body: { messages: [{ ...message('customer', 'sms', 'Kape mi baterie.', [4, 10, 5]), author_name: null, author_short_name: null }] } }
      : { status: 200, body: { id: roomId, person: { id: horakova, name: null, short_name: null, initial: null, name_forms: null, identifier: '+420 777 123 456' }, jobs: [], channels: ['sms'], reply_channel: 'sms' } },
  );
  provideServices(services);
  const screen = await open();

  expect(heardMessages(screen)).toEqual(['+420 777 123 456, SMS, dnes 10:05: Kape mi baterie.']);
  expect(textsOf(screen)).toContain('Místnost · +420 777 123 456 vidí tvoje i Bářiny zprávy');
  expect(textsOf(screen)).not.toContain('Bez jména');
});

it('zúžení na zakázku zavolá API s jejím filtrem a ukáže jen její zprávy', async () => {
  const server = serve();
  const screen = await open();

  await choose(screen, 'Koupelna 2024');

  expect(messageRequests(server).at(-1)?.query).toEqual({ job_id: bathroom, limit: '50' });
  expect(heardMessages(screen)).toEqual(['Horáková, e-mail, dnes 15:20: A dala by se udělat i dlažba v koupelně?']);
  expect(radio(screen, 'Koupelna 2024')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(radio(screen, 'Všechno')?.props.accessibilityState).toEqual({ checked: false, disabled: false });
  expect(textsOf(screen)).toContain('Místnost · zúženo na Koupelna 2024');
});

it('„Všechno“ vrátí historii napříč zakázkami bez filtru', async () => {
  const server = serve();
  const screen = await open(floor);

  await choose(screen, 'Všechno');

  expect(messageRequests(server).map((request) => request.query.job_id)).toEqual([floor, undefined]);
  expect(heardMessages(screen)).toHaveLength(4);
  expect(textsOf(screen)).toContain('Místnost · Horáková vidí tvoje i Bářiny zprávy');
});

it('otevřená z „Do místnosti“ u zakázky je hned zúžená na ni', async () => {
  const server = serve();
  const screen = await open(floor);

  expect(messageRequests(server).map((request) => request.query)).toEqual([{ job_id: floor, limit: '50' }]);
  expect(heardMessages(screen)).toHaveLength(3);
  expect(radio(screen, 'Podlaha 2026')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
});

it('ťuknutí na zvolenou zakázku znovu nic nenačítá', async () => {
  const server = serve();
  const screen = await open(floor);

  await choose(screen, 'Podlaha 2026');

  expect(messageRequests(server)).toHaveLength(1);
});

it('prázdná místnost řekne, že tu zatím nic není, prázdná zakázka mluví o zakázce', async () => {
  serve(() => ({ status: 200, body: { messages: [] } }));
  const screen = await open();

  expect(byLabel(screen, 'Zatím tu nic není. Jakmile si napíšete, uvidíš tu každou zprávu, kdo ji psal a kudy šla.')).toBeDefined();
  await choose(screen, 'Podlaha 2026');
  expect(byLabel(screen, 'K téhle zakázce tu nic není. Zprávy k ní se tu ukážou, jakmile o ní bude řeč.')).toBeDefined();
});

it('když historie nepřijde, proužek to řekne i čtečce a „Zkusit znovu“ ji načte', async () => {
  let fail = true;
  const server = serve(() => (fail ? { status: 500 } : { status: 200, body: { messages: history } }));
  const screen = await open();

  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
  expect(nativeSystem.announcements).toEqual(['Něco se pokazilo na naší straně. Zkus to znovu.']);
  expect(heardMessages(screen)).toEqual([]);

  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();
  await layOut(screen);

  expect(messageRequests(server)).toHaveLength(2);
  expect(heardMessages(screen)).toHaveLength(4);
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

it('posun k nejstarší zprávě dočte starší před ní a nechá je nad novějšími', async () => {
  const older = message('customer', 'sms', 'Úplně první zpráva', [2, 7, 0]);
  const server = serve(({ query }) => ({ status: 200, body: { messages: query.before_id ? [older] : fullPage } }));
  const screen = await open();

  await scrollTo(screen, 0);

  expect(messageRequests(server).at(-1)?.query).toEqual({ before_id: fullPage[0]?.id, limit: '50' });
  expect(heardMessages(screen)).toHaveLength(51);
  expect(heardMessages(screen)[0]).toBe('Horáková, SMS, po 7:00: Úplně první zpráva');
});

it('bez signálu zůstanou poslední zprávy a proužek řekne, že nejsi online', async () => {
  serve(({ query }) => (query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();

  await scrollTo(screen, 0);

  expect(textsOf(screen)).toContain('Nejsi online. Ukazuju poslední stav.');
  expect(heardMessages(screen)).toHaveLength(50);
});

it('otevřená bez signálu nic nečeká: proužek řekne proč, „Zpět k Báře“ i „Zkusit znovu“ jdou hned', async () => {
  const { services } = fakeServices(() => 'network');
  provideServices(services);
  const screen = await open();

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(byLabel(screen, 'Načítám historii místnosti')).toBeUndefined();
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeDefined();
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('pilulka Báry je tlačítko „Zpět k Báře“, které vrátí zpět', async () => {
  serve();
  const screen = await open();

  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('čtečka ohlásí jméno jako nadpis jednou i s tím, co místnost ukazuje, a filtr jako skupinu voleb', async () => {
  serve();
  const screen = await open();
  const reader = visibleToReaderOf(screen);

  expect(reader.filter((node) => node.props.accessibilityRole === 'header').map((node) => node.props.accessibilityLabel)).toEqual([
    'Jana Horáková, Místnost · Horáková vidí tvoje i Bářiny zprávy',
  ]);
  expect(reader.filter((node) => node.props.accessibilityLabel === 'Jana Horáková')).toEqual([]);
  expect(reader.find((node) => node.props.accessibilityRole === 'radiogroup')?.props.accessibilityLabel).toBe('Zúžit historii na zakázku');
  expect(reader.filter((node) => node.props.accessibilityRole === 'radio').map((node) => node.props.accessibilityLabel)).toEqual(['Všechno', 'Podlaha 2026', 'Koupelna 2024']);
});

it('místnost bez zakázek filtr nemá a hovor ze skrytého čísla nese kanál telefon i bez člověka', async () => {
  const { server, services } = fakeServices((request) =>
    request.path.endsWith('/messages')
      ? { status: 200, body: { messages: [{ ...message('customer', 'phone', 'Vzkaz: ozvěte se.', [4, 10, 5]), author_person_id: null, author_name: null, author_short_name: null, author_identifier: null }] } }
      : { status: 200, body: { id: roomId, person: null, jobs: [], channels: [], reply_channel: null } },
  );
  provideServices(services);
  const screen = await open();

  expect(server.requests).toHaveLength(2);
  expect(visibleToReaderOf(screen).some((node) => node.props.accessibilityRole === 'radiogroup')).toBe(false);
  expect(heardMessages(screen)).toEqual(['Skryté číslo, telefon, dnes 10:05: Vzkaz: ozvěte se.']);
  expect(textsOf(screen)).toContain('Místnost · Skryté číslo tyhle zprávy nevidí');
});

it.each([
  { channels: [], reply_channel: null, line: 'Místnost · Horáková tyhle zprávy nevidí' },
  { channels: ['email'], reply_channel: 'email', line: 'Místnost · Horáková vidí tvoje i Bářiny zprávy' },
])('řádka pod jménem člověka se řídí kanálem: $channels', async ({ channels, reply_channel, line }) => {
  serve(undefined, { ...room, channels, reply_channel });
  const screen = await open();

  expect(textsOf(screen)).toContain(line);
});

it('zúžená místnost bez kanálu dál říká zakázku', async () => {
  serve(undefined, { ...room, channels: [], reply_channel: null });
  const screen = await open();

  await choose(screen, 'Koupelna 2024');

  expect(textsOf(screen)).toContain('Místnost · zúženo na Koupelna 2024');
});

it('člověk bez jména i identifikátoru je „Bez jména“, zprávy nevidí a skryté číslo to není', async () => {
  const { services } = fakeServices((request) =>
    request.path.endsWith('/messages')
      ? { status: 200, body: { messages: [{ ...message('customer', 'sms', 'Dobrý den.', [4, 10, 5]), author_name: null, author_short_name: null, author_identifier: null }] } }
      : { status: 200, body: { id: roomId, person: { id: horakova, name: null, short_name: null, initial: null, name_forms: null, identifier: null }, jobs: [], channels: [], reply_channel: null } },
  );
  provideServices(services);
  const screen = await open();

  expect(heardMessages(screen)).toEqual(['Bez jména, SMS, dnes 10:05: Dobrý den.']);
  expect(textsOf(screen)).toContain('Bez jména');
  expect(textsOf(screen)).toContain('Místnost · Bez jména tyhle zprávy nevidí');
  expect(textsOf(screen)).not.toContain('Skryté číslo');
});

it('odchozí zpráva, která nedošla, ještě neodešla nebo o ní nevíme, má u bubliny slovo stavu i pro čtečku', async () => {
  const outgoing = (status: 'failed' | 'withdrawn' | 'queued' | 'unknown', author: 'tradesman' | 'assistant', body: string) => ({ ...message(author, 'sms', body, [4, 12, 0]), status });
  serve(() => ({
    status: 200,
    body: {
      messages: [
        outgoing('failed', 'tradesman', 'V sobotu jsem tam v 8.'),
        outgoing('withdrawn', 'assistant', 'Posílám nabídku.'),
        outgoing('queued', 'tradesman', 'Zítra se ozvu.'),
        outgoing('unknown', 'assistant', 'Potvrzuju sobotu.'),
        message('tradesman', 'sms', 'Odešlo.', [4, 13, 0]),
      ],
    },
  }));
  const screen = await open();

  expect(heardMessages(screen)).toEqual([
    'Ty osobně, SMS, dnes 12:00, Nedoručeno: V sobotu jsem tam v 8.',
    'Bára, AI za tebe, SMS, dnes 12:00, Neodešlo: Posílám nabídku.',
    'Ty osobně, SMS, dnes 12:00, Čeká na odeslání: Zítra se ozvu.',
    'Bára, AI za tebe, SMS, dnes 12:00, Nevím, jestli došla: Potvrzuju sobotu.',
    'Ty osobně, SMS, dnes 13:00: Odešlo.',
  ]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nedoručeno', 'Neodešlo', 'Čeká na odeslání', 'Nevím, jestli došla']));
});

it('avatar v hlavičce ukáže iniciálu z API', async () => {
  serve();
  const screen = await open();

  expect(textsOf(screen)).toContain('H');
  expect(textsOf(screen)).not.toContain('JH');
});
