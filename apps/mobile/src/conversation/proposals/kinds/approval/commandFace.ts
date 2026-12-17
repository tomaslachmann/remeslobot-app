import type { ProposalAnswer } from '@/conversation/proposals/proposalModule';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';

/**
 * Co o odloženém příkazu ví aplikace sama: věta, když ji návrh nenese, a co přesně odejde (`preview` jako text,
 * nebo vlastní obsah karty `card` s tím, co místo nadpisu řekne čtečka). `unavailable`: proč schválit teď nejde;
 * schválení je pak vypnuté a čtečka ten důvod řekne.
 */
export type CommandFace = {
  readonly sentence?: string;
  readonly preview?: string;
  readonly card?: Pick<CardContent, 'lead' | 'text' | 'rows' | 'total'> & { readonly spoken?: string };
  readonly unavailable?: string;
  /** Schválení pošle zákazníkovi zprávu řemeslníkovým jménem (#1038): karta pak u zákazníka se zákazem kontaktu upozorní. */
  readonly toCustomer?: boolean;
  /** Doklad, který schválení vystaví (#1508): po schválení jde z karty otevřít jeho PDF. */
  readonly document?: string;
};

/**
 * Doklad, který příkaz vystaví: koncept `document_id` se vystavením nemění na jiný záznam, takže je to i ID vystaveného
 * dokladu (faktura i dobropis). Bez čitelného ID karta PDF nenabídne.
 */
export const issuedDocument = ({ document_id: id }: ProposalAnswer): Pick<CommandFace, 'document'> => (typeof id === 'string' && id !== '' ? { document: id } : {});
