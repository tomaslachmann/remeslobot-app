/** SHA-256 jako hex přes Web Crypto: nezávislá kontrola otisku v testech (aplikace používá expo-crypto). */
export async function sha256Hex(value: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));

  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}
