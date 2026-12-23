import { useQueryClient } from '@tanstack/react-query';
import { useRef } from 'react';
import { answer } from '@/api/answer';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';

/**
 * Otevře v rozhovoru kartu k účtu (`POST /companies/{company}/account-deletion`, #323): „Smazat účet?“, u účtu
 * ke smazání „Obnovit účet?“. Nic nemaže ani neobnovuje, to až souhlas na kartě. `onOpened` dostane ID karty,
 * nebo `null`, když se napřed připravují data ke stažení. Online (ADR 0043).
 */
export function useAccountDeletionCard(companyId: string) {
  const { api } = useServices();
  const client = useQueryClient();
  const session = useSessionState();
  const userId = session.status === 'signedIn' ? session.me.id : null;
  const online = useOnline();
  const lastExport = useRef<boolean | null>(null);
  const mutation = useIdempotentMutation((key, withExport: boolean) =>
    answer(api.POST('/companies/{company}/account-deletion', { params: { path: { company: companyId }, header: key.headers() }, body: { with_export: withExport } })),
  );

  const open = (withExport: boolean, onOpened: (proposalId: string | null) => void) => {
    // Jiná volba je jiná akce, nesmí nést klíč té předchozí.
    if (lastExport.current !== withExport) mutation.resetKey();
    lastExport.current = withExport;
    mutation.mutate(withExport, {
      onSuccess: async ({ proposal_id: proposalId }) => {
        if (userId !== null) await client.invalidateQueries({ queryKey: proposalsKey(userId, companyId) });
        onOpened(proposalId);
      },
    });
  };

  return {
    open,
    busy: mutation.isPending,
    online,
    error: isRejection(mutation.error) ? mutation.error.message : null,
    forgetError: mutation.reset,
  };
}
