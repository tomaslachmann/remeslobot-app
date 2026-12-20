/** Číslo v E.164 (`+420602722777`) po třech číslicích („+420 602 722 777“): na velkém písmu se řádek láme mezi skupinami, ne uvnitř čísla. Jiná adresa (e-mail) zůstává, jak je. */
export function spacedAddress(address: string): string {
  return /^\+\d+$/.test(address) ? `+${(address.slice(1).match(/\d{1,3}/g) ?? []).join(' ')}` : address;
}
