import type { ProposalType } from './proposalModule';

/**
 * Texty návrhů v rozhovoru na jednom místě. „Ke schválení“, „Schválit“, „Ještě ne.“ a „Dobře.“ jsou
 * z návrhu (16b, 9a), „Jiný čas“ a „Odmítnout“ z 28a, „Potvrdit“ z ticketu. Věty otázek jsou volby
 * agenta k #171: návrh a kontrakt je nemají, server posílá jen odkazy. Popisky řádků srážky
 * rozhodl zakladatel 7. 11. 2026.
 */
export const proposalTexts = {
  /** Co řekne čtečka, když návrh přijde, až když je rozhovor otevřený. */
  arrived: {
    notice: 'Mám pro tebe zprávu.',
    question: 'Mám na tebe otázku.',
    approval: 'Potřebuju od tebe schválení.',
  } satisfies { readonly [Type in ProposalType]: string },
  alreadyDecided: 'Už vyřízeno.',
  answered: (choice: string) => `Tvoje odpověď: ${choice}`,
  notice: { acknowledge: 'Dobře.' },
  approval: {
    title: 'Ke schválení',
    approve: 'Schválit',
    decline: 'Ještě ne.',
    forCustomer: 'Pro zákazníka',
    resend: 'Nevím, jestli zpráva došla. Poslat ji znovu?',
    resendAnyway: 'Zpráva neodešla včas. Poslat ji i tak?',
    signatureMissing: 'Tohle se musí potvrdit podpisem v telefonu a ten aplikace zatím neumí.',
  },
  cancelOffer: { note: 'Čeká to na tebe už přes den. Mám to zrušit?', confirm: 'Zruš to.' },
  appointmentRequest: {
    sentence: 'Zákazník chce termín. Potvrdíš mu ho?',
    title: 'Žádost o termín',
    held: 'V kalendáři podrženo jako návrh.',
    confirm: 'Potvrdit',
    propose: 'Jiný čas',
    decline: 'Odmítnout',
  },
  appointmentCollision: {
    sentence: {
      appointment_collision: 'Dva zákazníci chtějí stejný čas. Navrhuju ho nechat prvnímu a druhému nabídnout jiný.',
      appointment_offer_collision: 'Zákazník chce čas, který jsi už nabídl někomu jinému. Navrhuju nechat platit tvoji nabídku a jemu nabídnout jiný.',
    },
    title: 'Stejný čas',
    kept: 'Čas zůstane',
    offered: 'Nabídnu jiný čas',
    released: 'Uvolním termín',
    alternatives: 'Jiné časy',
    accept: 'Souhlasím',
    decline: 'Rozhodnu sám.',
  },
  handoff: { sentence: 'Tady si nevím rady a potřebuju tebe.' },
};
