// Porozumění: poslední hodnoty jména, telefonu a adresy v argumentech nástrojů proti pravdě scénáře.
// Pravda je pevná (věty volajícího ze say), porovnání jen normalizovaným řetězcem a číslicemi.
import type { Row } from '../../../voice-latency/src/report/load.ts';

export const TRUTH = { name: 'Ferenc Lakatoš', phone: '777123456', address: 'Vinohradská 123, Praha 2' };

const normal = (value: unknown) => String(value ?? '').toLowerCase().replace(/[\s,.]+/g, ' ').trim();
const digits = (value: unknown) => String(value ?? '').replace(/\D/g, '');

export type Understanding = { name: string | null; phone: string | null; address: string | null; ok: { name: boolean; phone: boolean; address: boolean } };

/** Poslední neprázdná hodnota pole z volání nástrojů. */
const lastValue = (rows: readonly Row[], field: string): string | null =>
  rows
    .filter((row) => row.type === 'tool_call' && typeof row.input?.[field] === 'string' && row.input[field] !== '')
    .map((row) => String(row.input[field]))
    .at(-1) ?? null;

export function understandingOf(rows: readonly Row[]): Understanding {
  const name = lastValue(rows, 'name');
  const phone = lastValue(rows, 'phone');
  const address = lastValue(rows, 'where');
  return {
    name,
    phone,
    address,
    ok: {
      name: name !== null && normal(name).includes(normal(TRUTH.name)),
      phone: phone !== null && digits(phone).endsWith(TRUTH.phone),
      address: address !== null && normal(address).includes(normal('Vinohradská 123')) && normal(address).includes(normal('Praha 2')),
    },
  };
}
