// Klíč klienta pro stropy podle adresy (jako `ClientAddress` v API): IPv4 celá, IPv6 síť /64,
// protože jeden stroj má běžně celou /64.
import type { IncomingMessage } from 'node:http';
import { isIPv6 } from 'node:net';

/**
 * Za reverzní proxy je adresa socketu pořád ta její; skutečnou adresu klienta dopsala proxy do
 * `X-Forwarded-For`. Hlavičce se věří jen v počtu proxy, které nastavil provoz; klient si ji
 * jinak nastaví sám a strop obejde.
 */
export function clientAddressKey(req: IncomingMessage, trustedProxies: number): string {
  const forwarded = trustedProxies > 0 ? String(req.headers['x-forwarded-for'] ?? '').split(',').map((part) => part.trim()) : [];

  return networkKey(forwarded.at(-trustedProxies) || req.socket.remoteAddress || 'unknown');
}

export function networkKey(address: string): string {
  const mapped = /^::ffff:(\d+\.\d+\.\d+\.\d+)$/i.exec(address);
  if (mapped?.[1] !== undefined) return mapped[1];
  const plain = address.split('%')[0] ?? address;
  if (!isIPv6(plain)) return address;

  const [head = '', tail] = plain.split('::');
  const left = head === '' ? [] : head.split(':');
  const right = tail === undefined || tail === '' ? [] : tail.split(':');
  const groups = [...left, ...Array<string>(8 - left.length - right.length).fill('0'), ...right];

  return `${groups.slice(0, 4).map((group) => group.toLowerCase().replace(/^0+(?=.)/, '')).join(':')}::/64`;
}
