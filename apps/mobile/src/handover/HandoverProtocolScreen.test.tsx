import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { HandoverProtocolScreen } from './HandoverProtocolScreen';
import { handoverTexts as texts } from './handoverTexts';
import type { HandoverProtocol } from './signature/signHandoverProtocol';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 11, 22, 12, 0));
});
afterEach(async () => {
  await act(async () => onlineManager.setOnline(true));
  await unmountAll();
  vi.useRealTimers();
});

const PROTOCOL = '0192f0c1-7a3e-7000-8000-0000000000b1';
const JOB = '0192f0c1-7a3e-7000-8000-00000000000a';
const PATH = `/companies/${COMPANY}/handover-protocols/${PROTOCOL}`;
const SIGN_PATH = `${PATH}/signature`;
const PNG_HEADER = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

const draft: HandoverProtocol = {
  id: PROTOCOL,
  job_id: JOB,
  version: 3,
  work: 'Položená vinylová podlaha v obýváku a v chodbě, lišty.',
  reservations: 'Chybí lišta v předsíni, doplníme do pátku.',
  photo_file_ids: ['f-1', 'f-2'],
  signature_file_id: null,
  signed_at: null,
};
const signed: HandoverProtocol = { ...draft, version: 4, signature_file_id: 'f-9', signed_at: '2026-12-22T10:30:00.000000Z' };

type Reply = ReturnType<Parameters<typeof fakeServices>[0]>;

/** Odpověď na podpis: `'signed'` protokol na serveru podepíše a vrátí ho, cokoli jiného je odmítnutí nebo výpadek. */
type SignReply = 'signed' | Awaited<Reply>;

/**
 * Otevře protokol nad serverem, který drží jeho stav: čtení vrací, co na serveru je (`initial`, po podpisu
 * podepsaný), podpis odpovídá podle `sign`. Jinou odpověď na čtení dá `read`.
 */
async function open(sign: (request: Recorded) => SignReply | Promise<SignReply> = () => 'signed', initial: HandoverProtocol = draft, read?: () => Awaited<Reply>) {
  let stored = initial;
  const fake = fakeServices(async (request) => {
    if (request.method !== 'POST') return read?.() ?? { status: 200, body: stored };
    const reply = await sign(request);
    if (reply !== 'signed') return reply;
    stored = { ...signed, version: stored.version + 1 };

    return { status: 200, body: stored };
  });
  provideServices(fake.services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <HandoverProtocolScreen companyId={COMPANY} protocolId={PROTOCOL} />
    </QueryClientProvider>,
  );
  await settle();
  const pad = byLabel(screen, texts.pad.label);
  if (pad) await act(async () => pad.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: 300, height: 180 } } }));

  return { ...fake, screen, store: (protocol: HandoverProtocol) => void (stored = protocol), signs: () => fake.server.requests.filter((request) => request.method === 'POST'), reads: () => fake.server.requests.filter((request) => request.method === 'GET') };
}

const padOf = (screen: TestInstance) => byLabel(screen, texts.pad.label);
const touch = (x: number, y: number) => ({ nativeEvent: { locationX: x, locationY: y } });

/** Tah prstem po ploše přes dané body; plocha, která dotyk nebere (ukládá se), tah nezačne. */
async function stroke(screen: TestInstance, points: [number, number][]) {
  const pad = padOf(screen);
  if (!pad?.props.onStartShouldSetResponder()) return;
  const [first, ...rest] = points;
  await act(async () => pad.props.onResponderGrant(touch(...(first ?? [0, 0]))));
  for (const point of rest) await act(async () => padOf(screen)?.props.onResponderMove(touch(...point)));
  await act(async () => padOf(screen)?.props.onResponderRelease(touch(...(points.at(-1) ?? [0, 0]))));
}

const sign = (screen: TestInstance) => stroke(screen, [[40, 90], [120, 60], [220, 110]]);
const save = (screen: TestInstance) => buttonNamed(screen, texts.save);
const clear = (screen: TestInstance) => buttonNamed(screen, texts.clear);
const form = (request: Recorded | undefined) => request?.body as { version: string; file: File };
const bytesOf = async (request: Recorded | undefined) => [...new Uint8Array(await form(request).file.arrayBuffer())];

it('otevře protokol zakázky: co se předává, výhrady, počet fotek a prázdná plocha podpisu', async () => {
  const { screen, reads } = await open();

  expect(reads().map((request) => request.path)).toEqual([PATH]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining([texts.title, texts.work, draft.work, texts.reservations, draft.reservations, 'K protokolu patří 2 fotky.', texts.pad.placeholder]));
  expect(padOf(screen)?.props.accessibilityValue).toEqual({ text: texts.pad.empty });
});

it('protokol bez výhrad to řekne větou', async () => {
  const { screen } = await open(undefined, { ...draft, reservations: null, photo_file_ids: [] });

  expect(textsOf(screen)).toContain(texts.noReservations);
});

it('prázdný podpis nejde uložit a čtečka slyší proč; samotné ťuknutí na plochu podpis není', async () => {
  const { screen, signs } = await open();

  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(save(screen)?.props.accessibilityHint).toBe(texts.saveEmptyHint);
  expect(clear(screen)?.props.accessibilityState).toMatchObject({ disabled: true });

  await stroke(screen, [[100, 100]]);
  await tap(save(screen));

  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(signs()).toEqual([]);
});

it('po tahu prstem je plocha podepsaná, tah je vidět a uložit jde', async () => {
  const { screen } = await open();

  await sign(screen);

  expect(padOf(screen)?.props.accessibilityValue).toEqual({ text: texts.pad.signed });
  expect(byType(screen, 'Path').map((path) => path.props.d)).toEqual(['M40 90L120 60L220 110']);
  expect(textsOf(screen)).not.toContain(texts.pad.placeholder);
  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: false });
  expect(save(screen)?.props.accessibilityHint).toBe(texts.saveHint);
});

it('podpis jde smazat a zopakovat: po smazání je plocha prázdná a uložit nejde, dokud se zákazník nepodepíše znovu', async () => {
  const { screen } = await open();
  await sign(screen);

  await tap(clear(screen));

  expect(byType(screen, 'Path')).toEqual([]);
  expect(padOf(screen)?.props.accessibilityValue).toEqual({ text: texts.pad.empty });
  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: true });

  await stroke(screen, [[10, 10], [200, 150]]);

  expect(byType(screen, 'Path').map((path) => path.props.d)).toEqual(['M10 10L200 150']);
  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: false });
});

it('uložení pošle obrázek podpisu s verzí protokolu a klíčem; podle odpovědi je protokol podepsaný a zakázka dokončená', async () => {
  const { screen, signs, reads, server } = await open();
  server.setToken('device-token');
  await sign(screen);

  await tap(save(screen));
  await settle();

  expect(signs().map((request) => request.path)).toEqual([SIGN_PATH]);
  expect(signs()[0]?.headers.get('Idempotency-Key')).toMatch(/\S/);
  expect(signs()[0]?.headers.get('Authorization')).toBe('Bearer device-token');
  expect(form(signs()[0]).version).toBe('3');
  expect(form(signs()[0]).file).toMatchObject({ name: 'signature.png', type: 'image/png' });
  expect((await bytesOf(signs()[0])).slice(0, 8)).toEqual(PNG_HEADER);
  expect(textsOf(screen)).toContain(texts.justSigned);
  expect(nativeSystem.announcements).toContain(texts.justSigned);
  expect(padOf(screen)).toBeUndefined();
  expect(save(screen)).toBeUndefined();
  // Podpis zakázku dokončil: co se čte ze Šuplíku, se přečte znovu.
  expect(reads().length).toBeGreaterThan(1);
});

it('po podpisu vede hlavní tlačítko zpět na zakázku protokolu', async () => {
  const { screen } = await open();
  await sign(screen);
  await tap(save(screen));
  await settle();

  await tap(buttonNamed(screen, texts.backToJob.label));

  expect(nativeSystem.navigations.at(-1)).toEqual({ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: COMPANY, job: JOB } } });
});

it('během ukládání tlačítko pracuje, druhé ťuknutí nic nepošle a plocha další tah nevezme', async () => {
  let release: (reply: SignReply) => void = () => undefined;
  const { screen, signs } = await open(() => new Promise<SignReply>((resolve) => (release = resolve)));
  await sign(screen);

  await tap(save(screen));
  await settle();
  expect(save(screen)?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  expect(clear(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  await tap(save(screen));
  await stroke(screen, [[0, 0], [50, 50]]);
  expect(signs()).toHaveLength(1);
  expect(byType(screen, 'Path')).toHaveLength(1);

  release('signed');
  await settle();

  expect(signs()).toHaveLength(1);
  expect(textsOf(screen)).toContain(texts.justSigned);
});

it('výpadek sítě při ukládání: čitelná věta, podpis zůstane a další ťuknutí je tatáž akce se stejným klíčem i obrázkem', async () => {
  let reachable = false;
  const { screen, signs } = await open(() => (reachable ? 'signed' : 'network'));
  await sign(screen);

  await tap(save(screen));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(nativeSystem.announcements).toContain(networkFailure.message);
  expect(byType(screen, 'Path')).toHaveLength(1);

  reachable = true;
  await tap(save(screen));
  await settle();

  const [first, second] = signs();
  expect(second?.headers.get('Idempotency-Key')).toBe(first?.headers.get('Idempotency-Key'));
  expect(await bytesOf(second)).toEqual(await bytesOf(first));
  expect(textsOf(screen)).toContain(texts.justSigned);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
});

it('nový podpis po neúspěchu je nová akce: chyba zmizí a požadavek nese nový klíč a jiný obrázek', async () => {
  let reachable = false;
  const { screen, signs } = await open(() => (reachable ? 'signed' : 'network'));
  await sign(screen);
  await tap(save(screen));
  await settle();

  await tap(clear(screen));
  expect(textsOf(screen)).not.toContain(networkFailure.message);
  await stroke(screen, [[10, 10], [200, 150]]);
  reachable = true;
  await tap(save(screen));
  await settle();

  const [first, second] = signs();
  expect(second?.headers.get('Idempotency-Key')).not.toBe(first?.headers.get('Idempotency-Key'));
  expect(await bytesOf(second)).not.toEqual(await bytesOf(first));
});

it('bez připojení uložit nejde, obrazovka to řekne a podpis na ploše zůstane; po připojení uložit jde', async () => {
  const { screen, signs } = await open();
  await sign(screen);

  await act(async () => onlineManager.setOnline(false));
  await tap(save(screen));

  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(textsOf(screen)).toContain(texts.offline);
  expect(nativeSystem.announcements).toContain(texts.offline);
  expect(signs()).toEqual([]);
  expect(byType(screen, 'Path')).toHaveLength(1);

  await act(async () => onlineManager.setOnline(true));
  await settle();

  expect(textsOf(screen)).not.toContain(texts.offline);
  expect(save(screen)?.props.accessibilityState).toMatchObject({ disabled: false });
});

it('protokol mezitím podepsaný: věta serveru a obrazovka ho přečte znovu a ukáže jako podepsaný', async () => {
  const message = 'Protokol je už podepsaný a nemění se.';
  const { screen, store } = await open(() => ({ status: 422, body: { code: 'handover_protocol_signed', message } }));
  await sign(screen);
  store(signed);

  await tap(save(screen));
  await settle();

  expect(nativeSystem.announcements).toContain(message);
  expect(padOf(screen)).toBeUndefined();
  expect(textsOf(screen)).toContain('Zákazník podepsal 22. 12. a protokol se už nemění.');
});

it('protokol se mezitím změnil: věta serveru, protokol se přečte znovu a další uložení nese novou verzi a nový klíč', async () => {
  const message = 'Protokol se mezitím změnil. Přečti ho znovu.';
  const edited = { ...draft, version: 4, work: 'Položená podlaha v obýváku.' };
  const { screen, signs, store } = await open((request) => (form(request).version === '4' ? 'signed' : { status: 409, body: { code: 'conflict', message } }));
  await sign(screen);
  store(edited);

  await tap(save(screen));
  await settle();
  expect(textsOf(screen)).toEqual(expect.arrayContaining([message, edited.work]));
  expect(byType(screen, 'Path')).toHaveLength(1);

  await tap(save(screen));
  await settle();

  const [first, second] = signs();
  expect(form(second).version).toBe('4');
  expect(second?.headers.get('Idempotency-Key')).not.toBe(first?.headers.get('Idempotency-Key'));
  expect(textsOf(screen)).toContain(texts.justSigned);
});

it('podepsaný protokol se jen čte: den podpisu, žádná plocha ani uložení', async () => {
  const { screen } = await open(undefined, signed);

  expect(textsOf(screen)).toContain('Zákazník podepsal 22. 12. a protokol se už nemění.');
  expect(padOf(screen)).toBeUndefined();
  expect(save(screen)).toBeUndefined();
  expect(buttonNamed(screen, texts.backToJob.label)).toBeDefined();
});

it('protokol, který není, řekne větu serveru a plochu podpisu neukáže', async () => {
  const message = 'Záznam nebyl nalezen.';
  const { screen } = await open(undefined, draft, () => ({ status: 404, body: { code: 'not_found', message } }));

  expect(textsOf(screen)).toContain(message);
  expect(padOf(screen)).toBeUndefined();
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});
