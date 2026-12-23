/** SHA-256 nad bajty; v aplikaci `expo-crypto`, v testu Web Crypto. */
export type Sha256 = (data: Uint8Array) => Promise<Uint8Array>;

const BLOCK = 64;

const hex = (bytes: Uint8Array): string => Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

/** Bajty textu z číslic, `+` a oddělovačů (E.164 a jejich seznam jsou ASCII, takže UTF-8 je totéž). */
const ascii = (text: string): Uint8Array => Uint8Array.from(text, (char) => char.charCodeAt(0));

const joined = (first: Uint8Array, second: Uint8Array): Uint8Array => {
  const bytes = new Uint8Array(first.length + second.length);
  bytes.set(first);
  bytes.set(second, first.length);

  return bytes;
};

/** Klíč člena z `GET …/contacts/key`: 64 hex znaků jsou 32 bajtů; jiný tvar je chyba serveru (`null`). */
export function contactKey(keyHex: string): Uint8Array | null {
  if (!/^[0-9a-f]{64}$/i.test(keyHex)) return null;

  return Uint8Array.from({ length: 32 }, (_, index) => parseInt(keyHex.slice(index * 2, index * 2 + 2), 16));
}

/**
 * Otisk čísla: HMAC-SHA256 klíčem člena nad E.164, 64 malých hex znaků, stejně jako `ContactKeys::hash` na serveru (#236).
 * HMAC (RFC 2104) se skládá ze dvou SHA-256, protože `expo-crypto` umí jen otisk; klíč má 32 bajtů, do bloku se doplní nulami.
 */
export async function contactHash(sha256: Sha256, key: Uint8Array, e164: string): Promise<string> {
  const pad = (fill: number) => Uint8Array.from({ length: BLOCK }, (_, index) => (key[index] ?? 0) ^ fill);
  const inner = await sha256(joined(pad(0x36), ascii(e164)));

  return hex(await sha256(joined(pad(0x5c), inner)));
}

/** Otisk celého seznamu čísel v telefonu: podle něj telefon pozná, že se od poslední synchronizace nic nezměnilo. Server ho nedostane. */
export const listFingerprint = async (sha256: Sha256, numbers: readonly string[]): Promise<string> => hex(await sha256(ascii(numbers.join('\n'))));
