import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import type { RecordOrigin } from '@/drawer/records/row/recordOrigin';
import { useJob } from '@/drawer/sections/jobs/detail/useJob';
import { HandoverProtocolScreen } from '@/handover/HandoverProtocolScreen';
import { handoverTexts as texts } from '@/handover/handoverTexts';
import type { HandoverProtocol } from '@/handover/signature/signHandoverProtocol';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from './conversationScreen';
import type { Recorded } from './fakeServer';
import { fakeServices } from './fakeServices';
import { buttonNamed, byLabel, renderNative } from './renderNative';
import { provideServices } from './servicesMock';

const PROTOCOL = '0192f0c1-7a3e-7000-8000-0000000000b1';
export const JOB = '0192f0c1-7a3e-7000-8000-00000000000a';
export const PATH = `/companies/${COMPANY}/handover-protocols/${PROTOCOL}`;
const JOB_PATH = `/companies/${COMPANY}/drawer/records/jobs/${JOB}`;
export const SIGN_PATH = `${PATH}/signature`;
export const PNG_HEADER = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

export const draft: HandoverProtocol = {
  id: PROTOCOL,
  job_id: JOB,
  version: 3,
  work: 'Položená vinylová podlaha v obýváku a v chodbě, lišty.',
  reservations: 'Chybí lišta v předsíni, doplníme do pátku.',
  photo_file_ids: ['f-1', 'f-2'],
  signature_file_id: null,
  signed_at: null,
};
/** Znění, které na serveru mezitím někdo změnil. */
export const edited: HandoverProtocol = { ...draft, version: 4, work: 'Položená podlaha v obýváku.' };
export const signed: HandoverProtocol = { ...draft, version: 4, signature_file_id: 'f-9', signed_at: '2026-12-22T10:30:00.000000Z' };

type Reply = ReturnType<Parameters<typeof fakeServices>[0]>;

/** Odpověď na podpis: `'signed'` protokol na serveru podepíše a vrátí ho, cokoli jiného je odmítnutí nebo výpadek. */
export type SignReply = 'signed' | Awaited<Reply>;

/** Čtení zakázky ze stejného Šuplíku, jako ho drží detail pod protokolem. */
function JobBelow() {
  useJob(COMPANY, JOB);

  return null;
}

/**
 * Otevře protokol nad serverem, který drží jeho stav: čtení vrací, co na serveru je (`initial`, po podpisu
 * podepsaný), podpis odpovídá podle `sign`. Jinou odpověď na čtení dá `read`; `origin` říká, odkud se protokol otevřel.
 */
export async function open(sign: (request: Recorded) => SignReply | Promise<SignReply> = () => 'signed', initial: HandoverProtocol = draft, read?: () => Awaited<Reply>, origin?: RecordOrigin) {
  let stored = initial;
  const fake = fakeServices(async (request) => {
    if (request.path === JOB_PATH) return { status: 200, body: {} };
    if (request.method !== 'POST') return read?.() ?? { status: 200, body: stored };
    const reply = await sign(request);
    if (reply !== 'signed') return reply;
    stored = { ...signed, version: stored.version + 1 };

    return { status: 200, body: stored };
  });
  provideServices(fake.services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <JobBelow />
      <HandoverProtocolScreen companyId={COMPANY} protocolId={PROTOCOL} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();
  await layoutPad(screen);

  return { ...fake, screen, store: (protocol: HandoverProtocol) => void (stored = protocol), signs: () => fake.server.requests.filter((request) => request.method === 'POST'), reads: () => fake.server.requests.filter((request) => request.path === PATH), jobReads: () => fake.server.requests.filter((request) => request.path === JOB_PATH) };
}

export const padOf = (screen: TestInstance) => byLabel(screen, texts.pad.label);
export const noteOf = (screen: TestInstance) => byLabel(screen, texts.addReservation.label);

/** Rozměr plochy, jak ho nahlásí telefon po každém jejím vykreslení. */
export async function layoutPad(screen: TestInstance) {
  const pad = padOf(screen);
  if (pad) await act(async () => pad.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: 300, height: 180 } } }));
}

export const touch = (x: number, y: number) => ({ nativeEvent: { locationX: x, locationY: y } });

/** Tah prstem po ploše přes dané body; plocha, která dotyk nebere (ukládá se), tah nezačne. */
export async function stroke(screen: TestInstance, points: [number, number][]) {
  const pad = padOf(screen);
  if (!pad?.props.onStartShouldSetResponder()) return;
  const [first, ...rest] = points;
  await act(async () => pad.props.onResponderGrant(touch(...(first ?? [0, 0]))));
  for (const point of rest) await act(async () => padOf(screen)?.props.onResponderMove(touch(...point)));
  await act(async () => padOf(screen)?.props.onResponderRelease(touch(...(points.at(-1) ?? [0, 0]))));
}

export const sign = (screen: TestInstance) => stroke(screen, [[40, 90], [120, 60], [220, 110]]);
export const save = (screen: TestInstance) => buttonNamed(screen, texts.save);
export const clear = (screen: TestInstance) => buttonNamed(screen, texts.clear);
export const form = (request: Recorded | undefined) => request?.body as { version: string; reservations?: string; file: File };
export const bytesOf = async (request: Recorded | undefined) => [...new Uint8Array(await form(request).file.arrayBuffer())];
