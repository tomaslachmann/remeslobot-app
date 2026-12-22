import { createPublicKey, generateKeyPairSync, sign, verify } from 'node:crypto';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import answerVectors from '../../../../packages/contracts/signatures/proposal-answer.json';
import { COMPANY, open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { SigningFailure, type DeviceSigner } from '@/signature/deviceSigner';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Schválení s podpisem zařízení (#1784): list, Face ID a podepsaná odpověď, kterou ověří server. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const [vector] = answerVectors.vectors;
if (vector === undefined) throw new Error('Vektor souhlasu chybí.');

/** Návrh z vektoru serveru: obsah, jehož otisk zná kontrakt (`proposal-answer.json`). */
const signedProposal = {
  id: vector.proposal_id,
  type: 'approval',
  status: 'pending',
  payload: vector.payload,
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: null,
  requires_signature: true,
  created_at: '2026-12-05T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
};

const ANSWER = `${PROPOSALS_PATH}/${vector.proposal_id}/answer`;
/** Co server podpisem ověří (`ProposalSignature`), napsané ručně podle kontraktu: firma testu, návrh a otisk z vektoru. */
const SIGNED_MESSAGE = `{"answer":{"decision":"approve"},"company_id":"${COMPANY}","payload_hash":"${vector.payload_hash}","proposal_id":"${vector.proposal_id}"}`;

/** Klíč „v telefonu“: podepisuje jako Secure Enclave (ECDSA P-256 se SHA-256, DER) a zapisuje důvody dotazů. */
function phoneKey() {
  const { privateKey, publicKey } = generateKeyPairSync('ec', { namedCurve: 'prime256v1' });
  const reasons: string[] = [];
  const signer: DeviceSigner = {
    supported: true,
    publicKey: async () => publicKey.export({ format: 'der', type: 'spki' }).toString('base64'),
    sign: async (message, reason) => {
      reasons.push(reason);

      return sign('sha256', Buffer.from(message, 'utf8'), privateKey).toString('base64');
    },
  };
  /** Ověření jako na serveru (`openssl_verify` s registrovaným klíčem). */
  const accepts = (message: string, signature: string) =>
    verify('sha256', Buffer.from(message, 'utf8'), createPublicKey({ key: publicKey.export({ format: 'der', type: 'spki' }), format: 'der', type: 'spki' }), Buffer.from(signature, 'base64'));

  return { signer, reasons, accepts };
}

type Reply = { status: number; body?: unknown };
const answered: Reply = { status: 200, body: { proposal_id: vector.proposal_id, status: 'answered' } };

const DEVICE = /^\/devices\//;
const registered: Reply = { status: 200, body: { id: 'device-1' } };

async function conversation(signer: DeviceSigner, write: () => Reply = () => answered, register: () => Reply = () => registered) {
  const opened = await open(
    (request) =>
      request.method === 'POST'
        ? write()
        : request.method === 'PUT' && DEVICE.test(request.path)
          ? register()
          : { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null }) },
    () => ({ status: 200, body: { proposals: [signedProposal] } }),
  );
  opened.signing.current = signer;

  return opened;
}

const press = async (screen: TestInstance, label: string, index = 0) => {
  await tap(byType(screen, 'Pressable').filter((node) => node.props.accessibilityLabel === label)[index] ?? buttonNamed(screen, label));
  await settle();
};
const sheetOpen = (screen: TestInstance) => textsOf(screen).includes('Potvrdíš přesně to, co tu vidíš. Telefon se zeptá na kód telefonu.');
const answers = (server: Parameters<typeof requests>[0]) => requests(server, 'POST', ANSWER).map(({ body }) => body as { answer: unknown; payload_hash?: string; signature?: string });

it('Schválit nic neodešle, jen otevře list s větou a obsahem karty; zavření listu nic nepodepíše', async () => {
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer);

  await press(screen, 'Schválit');
  expect(sheetOpen(screen)).toBe(true);
  expect(textsOf(screen).filter((text) => text === 'Poslat Novákovi odpověď?')).toHaveLength(2);
  expect(textsOf(screen).filter((text) => text === 'Můžu v pátek v 8:00.')).toHaveLength(2);
  expect(answers(server)).toEqual([]);

  await press(screen, 'Zavřít');
  expect(sheetOpen(screen)).toBe(false);
  expect(phone.reasons).toEqual([]);
  expect(answers(server)).toEqual([]);
});

it('Podepsat a schválit pošle otisk obsahu a podpis, který server ověří; podpis jiného obsahu neprojde', async () => {
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer);

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  const [body] = answers(server);
  expect(body).toEqual({ answer: { decision: 'approve' }, payload_hash: vector.payload_hash, signature: expect.any(String) });
  expect(phone.accepts(SIGNED_MESSAGE, body?.signature ?? '')).toBe(true);
  expect(phone.accepts(SIGNED_MESSAGE.replace(vector.payload_hash, '0'.repeat(64)), body?.signature ?? '')).toBe(false);
  expect(phone.reasons).toEqual(['Potvrdit schválení']);
  expect(requests(server, 'POST', ANSWER)[0]?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(sheetOpen(screen)).toBe(false);
});

it('odmítnutí se nepodepisuje', async () => {
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer);

  await press(screen, 'Ještě ne.');

  expect(answers(server)).toEqual([{ answer: { decision: 'decline' } }]);
  expect(phone.reasons).toEqual([]);
});

it.each([
  ['cancelled', 'Potvrzení se nedokončilo, nic neodešlo.'],
  ['unavailable', 'V telefonu to teď potvrdit nejde. Nastav si v něm kód.'],
  ['failed', 'Ověření v telefonu se nepovedlo. Zkus to znovu.'],
  ['missing', 'Potvrzování v telefonu není nastavené, nic neodešlo. Zkontroluj, že máš nastavený kód telefonu, a zkus to znovu.'],
] as const)('podpis v telefonu %s nic neodešle a karta řekne proč', async (code, message) => {
  const { screen, server } = await conversation({ supported: true, publicKey: async () => null, sign: async () => Promise.reject(new SigningFailure(code)) });

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  expect(answers(server)).toEqual([]);
  expect(textsOf(screen)).toContain(message);
  expect(nativeSystem.announcements).toContain(message);
});

it.each([
  ['signature_required', 'Tohle musíš potvrdit kódem telefonu. Zkus to znovu.'],
  ['rejected_signature', 'Potvrzení z tohohle telefonu neprošlo. Když se to opakuje, odhlas se a přihlas znovu.'],
  ['payload_changed', 'Potvrzení nesedí s návrhem, nic neodešlo. Dej mi vědět.'],
])('odmítnutí serveru %s má srozumitelný text a karta zůstane k opakování', async (code, message) => {
  const { screen } = await conversation(phoneKey().signer, () => ({ status: 422, body: { code, message: 'Tohle musíš potvrdit Face ID nebo kódem telefonu.' } }));

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  expect(textsOf(screen)).toContain(message);
  expect(textsOf(screen)).not.toContain('Tohle musíš potvrdit Face ID nebo kódem telefonu.');
  expect(buttonNamed(screen, 'Schválit')?.props.accessibilityState).toEqual(expect.objectContaining({ disabled: false }));
});

it('telefon s Face ID ho jmenuje v listu i v odmítnutí serveru', async () => {
  const { screen, services } = await conversation(phoneKey().signer, () => ({ status: 422, body: { code: 'signature_required', message: 'x' } }));
  vi.spyOn(services.biometricLock, 'confirmationMethod').mockReturnValue('faceId');

  await press(screen, 'Schválit');
  expect(textsOf(screen)).toContain('Potvrdíš přesně to, co tu vidíš. Telefon se zeptá na Face ID nebo kód.');
  await press(screen, 'Potvrdit a schválit');

  expect(textsOf(screen)).toContain('Tohle musíš potvrdit Face ID nebo kódem telefonu. Zkus to znovu.');
});

it('nový podpis po odmítnutí jde se stejným klíčem idempotence (ADR 0038)', async () => {
  let rejections = 1;
  const { screen, server } = await conversation(phoneKey().signer, () => (rejections-- > 0 ? { status: 422, body: { code: 'rejected_signature', message: 'x' } } : answered));

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');
  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  const keys = requests(server, 'POST', ANSWER).map(({ headers }) => headers.get('Idempotency-Key'));
  expect(keys).toHaveLength(2);
  expect(keys[1]).toBe(keys[0]);
});

it('před podpisem se klíč zaregistruje na serveru a odpověď jde až po registraci', async () => {
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer);

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  const order = server.requests.filter(({ method }) => method === 'PUT' || method === 'POST').map(({ method, path }) => `${method} ${path}`);
  expect(order).toEqual(['PUT /devices/device-1', `POST ${ANSWER}`]);
  expect((server.requests.find(({ method }) => method === 'PUT')?.body as { signing_public_key?: string }).signing_public_key).toBe(await phone.signer.publicKey());
});

it('neprošlá registrace klíče nic neodešle, na obličej se neptá, řekne proč a další pokus ji zopakuje', async () => {
  let failures = 1;
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer, () => answered, () => (failures-- > 0 ? { status: 503 } : registered));

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');
  expect(answers(server)).toEqual([]);
  expect(phone.reasons).toEqual([]);
  expect(textsOf(screen)).toContain('Potvrzování se ještě nenastavilo, nic neodešlo. Zkontroluj připojení a zkus to znovu.');

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');
  expect(answers(server)).toHaveLength(1);
});

it('jiný klíč na serveru (signing_key_exists) nic neodešle, na obličej se neptá a radí odhlásit a přihlásit', async () => {
  const phone = phoneKey();
  const { screen, server } = await conversation(phone.signer, () => answered, () => ({ status: 422, body: { code: 'signing_key_exists', message: 'Zařízení už klíč má.' } }));

  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');

  expect(answers(server)).toEqual([]);
  expect(phone.reasons).toEqual([]);
  expect(textsOf(screen)).toContain('Potvrzování v tomhle telefonu přestalo platit, nic neodešlo. Odhlas se a přihlas znovu.');
});

it('telefon, který podepisovat neumí (Android do #1785), list neslibuje, nic neodešle a řekne pravdu', async () => {
  const { screen, server } = await conversation({ supported: false, publicKey: async () => null, sign: async () => Promise.reject(new SigningFailure('unsupported')) });

  await press(screen, 'Schválit');

  expect(sheetOpen(screen)).toBe(false);
  expect(answers(server)).toEqual([]);
  expect(textsOf(screen)).toContain('Tohle jde zatím schválit jen na iPhonu, nic neodešlo.');
});
