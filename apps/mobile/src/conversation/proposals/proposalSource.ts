import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import { previewQuery } from './agreements/agreementCard';
import type { PreviewAgreements } from './agreements/useAgreementCard';
import type { CardLine, RevisedCard } from './lines/cardLines';
import type { OpenProposal, ProposalTarget } from './proposalModule';
import { signedAnswer, type Signing } from './signature/signedAnswer';

/** Odkud se návrhy čtou a kam jde rozhodnutí. Neúspěch vyhodí `Rejection`. */
export type ProposalSource = {
  /** Návrhy, které čekají na rozhodnutí, od nejstaršího. */
  readonly open: () => Promise<readonly OpenProposal[]>;
  readonly target: (proposal: OpenProposal) => ProposalTarget;
  /** Karta dohod po výběru, který ještě neodešel (#2538); nic neukládá. */
  readonly previewAgreements: PreviewAgreements;
  /** Přepsané položky karty (#1490): všechny položky v pořadí karty s verzí konceptu z karty; neúspěch (i konflikt 409) vyhodí `Rejection`. */
  readonly reviseLines: (proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[], key: IdempotencyHeader) => Promise<RevisedCard>;
};

/** Klíč výpisu návrhů v cache. Nese i uživatele: telefon může střídat účty. */
export const proposalsKey = (userId: string, companyId: string) => ['proposals', userId, companyId];

/**
 * Návrhy firmy `companyId` z API (#170, #556). Podepsaná odpověď (#1784) nese `payload_hash`
 * a `signature` z obsahu návrhu, jak ho výpis ukázal.
 */
export function apiProposalSource(api: ApiClient, companyId: string, signing: Signing): ProposalSource {
  return {
    open: async () => (await answer(api.GET('/companies/{company}/proposals', { params: { path: { company: companyId } } }))).proposals,
    target: (proposal) => {
      const path = { company: companyId, proposal: proposal.id };
      const post = (body: components['schemas']['AnswerRequest'], key: IdempotencyHeader) =>
        answer(api.POST('/companies/{company}/proposals/{proposal}/answer', { params: { path, header: key }, body }));

      return {
        answer: (body, key, options) => (options?.signed ? signedAnswer(signing, companyId, proposal, body, (signed) => post({ answer: body, ...signed }, key)) : post({ answer: body }, key)),
        confirmCancel: (key) => answer(api.POST('/companies/{company}/proposals/{proposal}/confirm-cancel', { params: { path, header: key } })),
      };
    },
    previewAgreements: (proposal, selection) => answer(api.GET('/companies/{company}/proposals/{proposal}/preview', { params: { path: { company: companyId, proposal: proposal.id }, query: previewQuery(selection) } })),
    reviseLines: (proposal, expectedVersion, lines, key) =>
      answer(api.PUT('/companies/{company}/proposals/{proposal}/lines', { params: { path: { company: companyId, proposal: proposal.id }, header: key }, body: { expected_version: expectedVersion, lines: [...lines] } })),
  };
}
