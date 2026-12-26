/**
 * Názvy oblastí samostatnosti pro Dohody i kartu návrhu (#489).
 * `invoice_facts`: jen částka, splatnost a položky vystavené faktury, které Bára řekne zákazníkovi (#1930, #635). `messages`: jen
 * zprávy, které Bára zákazníkovi píše vlastními slovy, ne šablony (zakladatel 14. 12. 2026: „Jen vlastní zprávy Báry
 * (Doporučeno)“, #2023). `quote_follow_ups`: šablona připomenutí nabídky, rozhoduje o ní i novější dohoda o penězích (#56).
 * `message_receipts`: potvrzení, že Bára zprávu od zákazníka předala, rozhoduje o něm i novější dohoda o zprávách (#56).
 */
export const autonomyAreas = { appointments: 'Termíny', messages: 'Zprávy vlastními slovy', money: 'Peníze', invoice_facts: 'Částka, splatnost a položky faktury', accountant_pack: 'Podklady pro účetní', message_receipts: 'Potvrzení přijetí zprávy', quote_follow_ups: 'Připomínání nabídek', papers: 'Poslání dokumentů zákazníkovi' } as Readonly<Record<string, string>>;

export const allowanceLabels = {
  customer: 'U tohoto zákazníka se příště neptat',
  everyone: 'Příště se neptat u nikoho',
} as const;
