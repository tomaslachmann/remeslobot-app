import { runInNewContext } from 'node:vm';
import { afterEach, expect, it, vi } from 'vitest';
import { start, stopAll } from '../conversation/testing/harness.ts';

afterEach(stopAll);

/** Falešný `WebSocket`, ať test řídí výpadky. */
class FakeSocket {
  static opened: FakeSocket[] = [];
  onmessage: ((event: { data: string }) => void) | null = null;
  onclose: ((event: { code: number }) => void) | null = null;
  onopen: (() => void) | null = null;
  closedByClient = false;

  constructor(readonly url: URL) {
    FakeSocket.opened.push(this);
  }

  deliver(event: unknown): void {
    this.onmessage?.({ data: JSON.stringify(event) });
  }

  open(): void {
    this.onopen?.();
  }

  drop(code = 1006): void {
    this.onclose?.({ code });
  }

  close(): void {
    this.closedByClient = true;
  }
}

/**
 * Skript tak, jak ho dostane prohlížeč, spuštěný nad falešným DOM. Odhalí i kód, který by v
 * obyčejném skriptu neběžel (třeba `import`).
 */
async function browser(fetchTo: (url: string, init: { body: URLSearchParams }) => Promise<unknown> = async () => ({ type: 'opaqueredirect', ok: false })) {
  FakeSocket.opened = [];
  const { app } = await start({});
  const script = await (await fetch(`http://127.0.0.1:${app}/storefront-client.js`)).text();

  /** Prvek falešného DOM: stačí to, co skript používá. */
  const element = (tag: string) => {
    const handlers: (() => void)[] = [];
    const node = {
      tag, textContent: '', type: '', disabled: false, hidden: false, removed: false, children: [] as unknown[], attributes: {} as Record<string, string>,
      setAttribute: (name: string, value: string) => { node.attributes[name] = value; },
      addEventListener: (_: string, handler: () => void) => { handlers.push(handler); },
      append: (child: unknown) => { node.children.push(child); },
      remove: () => { node.removed = true; },
      click: () => { for (const handler of handlers) handler(); },
    };

    return node;
  };
  const appended: ReturnType<typeof element>[] = [];
  const replies: string[] = [];
  const typing = { textContent: '' };
  const received = { hidden: true };
  const view = { dataset: { slug: 'podlahy', gateway: 'http://gateway.test', assistant: 'Honza', send: 'http://vyloha.test/podlahy', token: 'csrf-token' } };
  const nodes: Record<string, unknown> = {
    '#storefront-live': view,
    '#storefront-replies': { append: (node: ReturnType<typeof element>) => { appended.push(node); if (node.tag === 'p') replies.push(node.textContent); } },
    '#storefront-typing': typing,
    '#storefront-received': received,
  };
  const listeners: Record<string, ((event: unknown) => void)[]> = {};
  const on = (name: string, listener: (event: unknown) => void) => {
    (listeners[name] ??= []).push(listener);
  };
  const fire = (name: string, event: unknown = {}) => { for (const listener of listeners[name] ?? []) listener(event); };
  const timers = new Map<number, () => void>();
  const delays: number[] = [];
  let nextTimer = 0;
  const document = {
    visibilityState: 'visible',
    querySelector: (selector: string) => nodes[selector] ?? null,
    createElement: element,
    addEventListener: on,
  };
  const window = {
    setTimeout: (run: () => void, delay: number) => {
      delays.push(delay);
      timers.set(++nextTimer, run);

      return nextTimer;
    },
    clearTimeout: (id: number | undefined) => { if (id !== undefined) timers.delete(id); },
    addEventListener: on,
  };

  runInNewContext(script, { document, window, location: { href: 'http://vyloha.test/podlahy' }, URL, URLSearchParams, fetch: fetchTo, WebSocket: FakeSocket, Math, JSON, Set, String });

  return {
    appended,
    replies,
    typing,
    received,
    document,
    fire,
    timers,
    delays,
    /** Spustí čekající znovupřipojení; vrátí, jestli nějaké bylo. */
    wake: () => {
      const pending = [...timers];
      timers.clear();
      for (const [, run] of pending) run();

      return pending.length > 0;
    },
    last: () => FakeSocket.opened.at(-1) as FakeSocket,
  };
}

const tradesman = { kind: 'tradesman', name: 'Jan Hájek' };
const message = (id: string, cursor: string, author: object = tradesman) => ({ type: 'message', id, text: `Text ${id}`, cursor, author });

it('ukáže psaní jménem z persony a po výpadku se znovu připojí od kurzoru bez zdvojení', async () => {
  const page = await browser();
  expect(FakeSocket.opened).toHaveLength(1);
  expect(page.last().url.href).toBe('ws://gateway.test/storefront/live/podlahy?after=0%3A0');

  page.last().deliver({ type: 'typing', active: true });
  expect(page.typing.textContent).toBe('Honza píše…');
  page.last().deliver(message('a', '1:1'));
  page.last().deliver({ type: 'typing', active: false });
  expect(page.typing.textContent).toBe('');

  page.last().deliver({ type: 'typing', active: true });
  page.last().drop();
  expect(page.typing.textContent).toBe('');
  expect(page.wake()).toBe(true);
  expect(FakeSocket.opened).toHaveLength(2);
  expect(page.last().url.searchParams.get('after')).toBe('1:1');

  // Laravel znovu pošle i to, co klient už má, a pak zmeškanou zprávu.
  page.last().deliver(message('a', '1:1'));
  page.last().deliver(message('b', '2:1'));
  expect(page.replies).toEqual(['Jan Hájek: Text a', 'Jan Hájek: Text b']);
});

it('u zprávy ukáže autora: řemeslníka jeho jménem, Báru jejím jménem s označením AI', async () => {
  const page = await browser();

  page.last().deliver(message('a', '1:1'));
  page.last().deliver(message('b', '2:1', { kind: 'assistant', name: 'Bára' }));
  expect(page.replies).toEqual(['Jan Hájek: Text a', 'Bára (AI): Text b']);
});

it('kód 1008 a 1000 znovupřipojení ukončí; po návratu na stránku se zkusí znovu', async () => {
  const page = await browser();

  page.last().drop(1008);
  expect(page.wake()).toBe(false);
  expect(FakeSocket.opened).toHaveLength(1);

  page.fire('focus');
  expect(FakeSocket.opened).toHaveLength(2);
  page.last().drop(1000);
  expect(page.wake()).toBe(false);
  expect(FakeSocket.opened).toHaveLength(2);
});

it('odmítnutí při handshaku nevede k věčným pokusům a čas čekání roste, dokud nepřijde událost', async () => {
  const random = vi.spyOn(Math, 'random').mockReturnValue(1);
  const page = await browser();

  page.last().drop();
  let rounds = 1;
  while (page.wake()) {
    page.last().drop();
    rounds += 1;
    expect(rounds).toBeLessThan(20);
  }
  expect(rounds).toBe(8);
  expect(FakeSocket.opened).toHaveLength(8);
  random.mockRestore();
});

it('čekání roste, dokud nepřijde událost; samotné otevření spojení ho nenuluje', async () => {
  const random = vi.spyOn(Math, 'random').mockReturnValue(1);
  const page = await browser();

  page.last().drop();
  page.wake();
  page.last().drop();
  page.wake();
  page.last().drop();
  expect(page.delays).toEqual([500, 1000, 2000]);
  page.wake();

  page.last().deliver({ type: 'typing', active: false });
  page.last().drop();
  expect(page.delays.at(-1)).toBe(500);
  random.mockRestore();
});

it('skrytá karta spojení zavře a po návratu dočte od kurzoru', async () => {
  const page = await browser();
  const first = page.last();
  first.deliver(message('a', '1:1'));

  page.document.visibilityState = 'hidden';
  page.fire('visibilitychange');
  expect(first.closedByClient).toBe(true);
  expect(page.timers.size).toBe(0);
  expect(FakeSocket.opened).toHaveLength(1);

  page.document.visibilityState = 'visible';
  page.fire('visibilitychange');
  expect(FakeSocket.opened).toHaveLength(2);
  expect(page.last().url.searchParams.get('after')).toBe('1:1');
});

it('po zavření stránky nezkouší připojení a při návratu z cache se vrátí', async () => {
  const page = await browser();

  page.fire('pagehide');
  expect(page.last().closedByClient).toBe(true);
  expect(page.wake()).toBe(false);

  page.fire('pageshow', { persisted: true });
  expect(FakeSocket.opened).toHaveLength(2);
});

const offer = (id: string, cursor: string, quickReplies: string[]) => ({ ...message(id, cursor, { kind: 'assistant', name: 'Bára' }), quickReplies });
const offerGroup = (page: Awaited<ReturnType<typeof browser>>) => page.appended.filter((node) => node.tag === 'div');

it('časy z nabídky jsou skutečná tlačítka ve skupině s popiskem; ťuknutí odešle text tlačítka a nabídka zmizí', async () => {
  const sent: { url: string; body: URLSearchParams }[] = [];
  const page = await browser(async (url, init) => {
    sent.push({ url, body: init.body });

    return { type: 'opaqueredirect', ok: false };
  });

  page.last().deliver(offer('a', '1:1', ['Ve středu 11. listopadu v 10:00', 'Ve středu 11. listopadu ve 12:00']));
  const [group] = offerGroup(page);
  const buttons = group?.children as ReturnType<typeof page.appended.at>[];
  expect(group?.attributes).toEqual({ role: 'group', 'aria-label': 'Nabídnuté časy' });
  expect(buttons.map((button) => [button?.tag, button?.type, button?.textContent])).toEqual([
    ['button', 'button', 'Ve středu 11. listopadu v 10:00'], ['button', 'button', 'Ve středu 11. listopadu ve 12:00'],
  ]);

  buttons[1]?.click();
  buttons[0]?.click();
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(sent).toHaveLength(1);
  expect(sent[0]?.url).toBe('http://vyloha.test/podlahy');
  expect(Object.fromEntries(sent[0]?.body ?? [])).toEqual({ _token: 'csrf-token', text: 'Ve středu 11. listopadu ve 12:00' });
  expect(group?.removed).toBe(true);
  // Zákazník vidí svou zprávu hned a žádné „Zpráva byla přijata.“ se neukáže.
  expect(page.replies).toEqual(['Bára (AI): Text a', 'Vy: Ve středu 11. listopadu ve 12:00']);
  const [optimistic] = page.appended.filter((node) => node.textContent.startsWith('Vy:'));

  // Až zprávu pošle API, optimistický řádek zmizí a zpráva se nezdvojí.
  page.last().deliver({ type: 'message', id: 'c', text: 'Ve středu 11. listopadu ve 12:00', cursor: '2:1', author: { kind: 'customer', name: '' } });
  expect(optimistic?.removed).toBe(true);
  expect(page.replies).toEqual(['Bára (AI): Text a', 'Vy: Ve středu 11. listopadu ve 12:00', 'Vy: Ve středu 11. listopadu ve 12:00']);
  page.last().deliver({ type: 'message', id: 'c', text: 'Ve středu 11. listopadu ve 12:00', cursor: '2:1', author: { kind: 'customer', name: '' } });
  expect(page.replies).toHaveLength(3);
});

it('zákazníkova zpráva z API je řádek s označením „Vy:“, i po obnovení stránky z historie', async () => {
  const page = await browser();

  page.last().deliver({ type: 'message', id: 'a', text: 'Kdy můžete?', cursor: '1:1', author: { kind: 'customer', name: '' } });
  page.last().deliver(message('b', '2:1', { kind: 'assistant', name: 'Bára' }));
  expect(page.replies).toEqual(['Vy: Kdy můžete?', 'Bára (AI): Text b']);
});

it('další zpráva nabídku zruší a odmítnuté ťuknutí tlačítka vrátí k použití', async () => {
  const page = await browser(async () => ({ type: 'basic', ok: false }));

  page.last().deliver(offer('a', '1:1', ['Ve středu 11. listopadu v 10:00']));
  const [first] = offerGroup(page);
  const button = first?.children[0] as { click: () => void; disabled: boolean };
  button.click();
  expect(button.disabled).toBe(true);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(button.disabled).toBe(false);
  expect(first?.removed).toBe(false);
  expect(page.appended.find((node) => node.textContent.startsWith('Vy:'))?.removed).toBe(true);

  page.last().deliver(message('b', '2:1'));
  expect(first?.removed).toBe(true);
});

it('výpadek spojení při odeslání tlačítka (fetch odmítne) tlačítka vrátí a potvrzení neukáže', async () => {
  const page = await browser(async () => { throw new Error('offline'); });

  page.last().deliver(offer('a', '1:1', ['Ve středu 11. listopadu v 10:00']));
  const [group] = offerGroup(page);
  const button = group?.children[0] as { click: () => void; disabled: boolean };
  button.click();
  expect(button.disabled).toBe(true);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(button.disabled).toBe(false);
  expect(group?.removed).toBe(false);
  expect(group?.hidden).toBe(false);
  expect(page.appended.filter((node) => node.textContent.startsWith('Vy:')).every((node) => node.removed)).toBe(true);
});

it('dvě ťuknutí za sebou nezanechají osiřelý ani zdvojený řádek; zprávy z API nahrazují nejstarší první', async () => {
  const page = await browser();
  const texts = ['Ve středu 11. listopadu v 10:00', 'Ve čtvrtek 12. listopadu v 10:00'];
  const rows = () => page.appended.filter((node) => node.textContent.startsWith('Vy:'));

  page.last().deliver(offer('a', '1:1', [texts[0] ?? '']));
  (offerGroup(page)[0]?.children[0] as { click: () => void }).click();
  await new Promise((resolve) => setTimeout(resolve, 0));
  // Nová nabídka dřív, než první ťuknutí potvrdilo API.
  page.last().deliver(offer('b', '2:1', [texts[1] ?? '']));
  (offerGroup(page)[1]?.children[0] as { click: () => void }).click();
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(rows().map((node) => [node.textContent, node.removed])).toEqual([[`Vy: ${texts[0]}`, false], [`Vy: ${texts[1]}`, false]]);

  page.last().deliver({ type: 'message', id: 'c1', text: texts[0], cursor: '3:1', author: { kind: 'customer', name: '' } });
  expect(rows().map((node) => node.removed)).toEqual([true, false, false]);
  page.last().deliver({ type: 'message', id: 'c2', text: texts[1], cursor: '4:1', author: { kind: 'customer', name: '' } });
  expect(rows().map((node) => node.removed)).toEqual([true, true, false, false]);
});

it('odmítnuté fetch odebere jen řádek svého ťuknutí, ne druhého čekajícího', async () => {
  let calls = 0;
  const page = await browser(() => (++calls === 1 ? new Promise((_, reject) => setTimeout(() => reject(new Error('offline')), 5)) : new Promise(() => undefined)));
  const rows = () => page.appended.filter((node) => node.textContent.startsWith('Vy:'));

  page.last().deliver(offer('a', '1:1', ['První']));
  (offerGroup(page)[0]?.children[0] as { click: () => void }).click();
  page.last().deliver(offer('b', '2:1', ['Druhý']));
  (offerGroup(page)[1]?.children[0] as { click: () => void }).click();
  await new Promise((resolve) => setTimeout(resolve, 20));

  expect(rows().map((node) => [node.textContent, node.removed])).toEqual([['Vy: První', true], ['Vy: Druhý', false]]);
});

it('bez živého spojení klient ukáže potvrzení odeslání, s fungujícím spojením zůstane skryté', async () => {
  const broken = await browser();
  expect(broken.received.hidden).toBe(true);
  broken.last().drop();
  expect(broken.received.hidden).toBe(false);

  const working = await browser();
  working.last().open();
  working.last().drop();
  expect(working.received.hidden).toBe(true);

  const delivering = await browser();
  delivering.last().deliver(message('a', '1:1'));
  delivering.last().drop();
  expect(delivering.received.hidden).toBe(true);
});
