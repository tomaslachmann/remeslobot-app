import { createPublicKey, verify } from 'node:crypto';
import { describe, expect, it, vi } from 'vitest';
import deviceVector from '../../../../packages/contracts/signatures/device-signature.json';
import jcs from '../../../../packages/contracts/signatures/jcs.json';
import answerVectors from '../../../../packages/contracts/signatures/proposal-answer.json';
import { sha256Hex } from '@/testSupport/sha256Hex';
import { canonicalJson } from './canonicalJson';
import { SigningFailure, type DeviceSigner } from './deviceSigner';
import { nativeDeviceSigner } from './nativeDeviceSigner';
import { signProposalAnswer } from './proposalSignature';

vi.mock('expo', () => ({ requireOptionalNativeModule: () => null }));

const [vector] = answerVectors.vectors;
if (vector === undefined) throw new Error('Vektor souhlasu chybí.');

/** Podpisy vektoru: zpráva, kterou telefon podepíše, dostane podpis z `device-signature.json`. */
function recordingSigner() {
  const calls: { message: string; reason: string }[] = [];
  const signer: DeviceSigner = {
    supported: true,
    publicKey: async () => deviceVector.public_key_spki,
    sign: async (message, reason) => {
      calls.push({ message, reason });

      return deviceVector.signature;
    },
  };

  return { signer, calls };
}

/** Ověří podpis klíčem vektoru stejně jako server (`openssl_verify`, SHA-256, DER). */
const serverAccepts = (message: string, signature: string) =>
  verify('sha256', Buffer.from(message, 'utf8'), createPublicKey({ key: Buffer.from(deviceVector.public_key_spki, 'base64'), format: 'der', type: 'spki' }), Buffer.from(signature, 'base64'));

const sign = (signer: DeviceSigner, payload: unknown = vector.payload) =>
  signProposalAnswer(signer, sha256Hex, { companyId: vector.company_id, proposalId: vector.proposal_id, payload, answer: vector.answer, reason: 'Schválit návrh' });

describe('kanonický JSON (RFC 8785)', () => {
  it.each(jcs.vectors)('$name', async ({ input, canonical, sha256 }) => {
    expect(canonicalJson(input)).toBe(canonical);
    expect(await sha256Hex(canonicalJson(input))).toBe(sha256);
  });

  it('hodnotu, kterou JSON nezná, odmítne', () => {
    expect(() => canonicalJson(Number.NaN)).toThrow(RangeError);
    expect(() => canonicalJson(() => null)).toThrow(TypeError);
  });
});

describe('podpis souhlasu s návrhem', () => {
  it('otisk obsahu a podepisovaná zpráva jsou přesně podle vektoru serveru', async () => {
    const { signer, calls } = recordingSigner();

    expect(await sign(signer)).toEqual({ payload_hash: vector.payload_hash, signature: deviceVector.signature });
    expect(calls).toEqual([{ message: vector.signed_message, reason: 'Schválit návrh' }]);
  });

  it('podpis zprávy projde ověřením jako na serveru, podpis jiného obsahu ne', async () => {
    const { signer, calls } = recordingSigner();
    await sign(signer);
    await sign(signer, { ...vector.payload, text: 'Poslat Novákovi jinou odpověď?' });
    const [approved, changed] = calls;

    expect(serverAccepts(approved?.message ?? '', deviceVector.signature)).toBe(true);
    expect(changed?.message).not.toBe(approved?.message);
    expect(serverAccepts(changed?.message ?? '', deviceVector.signature)).toBe(false);
  });

  it('ID firmy a návrhu jdou do zprávy malými písmeny jako na serveru', async () => {
    const { signer, calls } = recordingSigner();
    await signProposalAnswer(signer, sha256Hex, { companyId: vector.company_id.toUpperCase(), proposalId: vector.proposal_id.toUpperCase(), payload: vector.payload, answer: vector.answer, reason: '' });

    expect(calls[0]?.message).toBe(vector.signed_message);
  });

  it('veřejný klíč iOS je předpona SPKI z vektoru a bod X9.63', () => {
    const spki = Buffer.concat([Buffer.from(deviceVector.spki_prefix, 'base64'), Buffer.from(deviceVector.public_key_x963, 'base64')]);

    expect(spki.toString('base64')).toBe(deviceVector.public_key_spki);
  });
});

describe('nativní podpis', () => {
  const module = (failure: unknown) => ({ publicKey: async () => Promise.reject(failure), sign: async () => Promise.reject(failure) });

  it.each([
    ['ERR_SIGNING_CANCELLED', 'cancelled'],
    ['ERR_SIGNING_UNAVAILABLE', 'unavailable'],
    ['ERR_SIGNING_KEY_MISSING', 'missing'],
    [undefined, 'failed'],
  ])('chyba modulu %s je %s', async (code, expected) => {
    await expect(nativeDeviceSigner(module({ code })).sign('zpráva', 'důvod')).rejects.toEqual(new SigningFailure(expected as SigningFailure['code']));
  });

  it('bez modulu telefon podpis neumí: klíč nemá a podpis odmítne', async () => {
    const signer = nativeDeviceSigner(null);

    expect(signer.supported).toBe(false);
    expect(await signer.publicKey()).toBeNull();
    await expect(signer.sign('zpráva', 'důvod')).rejects.toMatchObject({ code: 'unsupported' });
  });

  it('veřejný klíč, který telefon nevydá, je null: zařízení se zaregistruje bez klíče', async () => {
    expect(await nativeDeviceSigner(module({ code: 'ERR_SIGNING_UNAVAILABLE' })).publicKey()).toBeNull();
    expect(await nativeDeviceSigner({ publicKey: async () => 'spki', sign: async () => 'sig' }).publicKey()).toBe('spki');
    expect(nativeDeviceSigner({ publicKey: async () => 'spki', sign: async () => 'sig' }).supported).toBe(true);
  });
});
