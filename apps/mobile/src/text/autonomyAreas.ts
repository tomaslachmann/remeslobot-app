/**
 * `invoice_facts`: jen částka, splatnost a položky vystavené faktury, které Bára řekne zákazníkovi (#1930, #635). `messages`: jen
 * zprávy, které Bára zákazníkovi píše vlastními slovy; upomínky a další šablony dál schvaluješ (zakladatel 14. 12. 2026:
 * „Jen vlastní zprávy Báry (Doporučeno)“, #2023).
 */
export const autonomyAreas = { appointments: 'Termíny', messages: 'Zprávy vlastními slovy', money: 'Peníze', invoice_facts: 'Částka, splatnost a položky faktury', accountant_pack: 'Podklady pro účetní', papers: 'Poslání dokumentů zákazníkovi' } as Readonly<Record<string, string>>;

export const allowanceLabels = {
  customer: 'U tohoto zákazníka se příště neptat',
  everyone: 'Příště se neptat u nikoho',
} as const;
