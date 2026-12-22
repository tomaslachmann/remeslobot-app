import { useQueryClient } from '@tanstack/react-query';
import { useMemo } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { drawerTexts } from '../drawerTexts';
import { useDrawerKey, useDrawerRead } from '../source/useDrawerRead';
import { apiExportSource, type LatestExport } from './exportSource';
import { exportTexts } from './exportTexts';
import { exportViews, noExportView, type ExportStep } from './exportViews';
import { useShareExport } from './useShareExport';

/** Jak často se čte stav, dokud se export připravuje. */
export const EXPORT_POLL_MS = 3_000;

const EXPORT = ['export'] as const;

/** Co karta „Odnes si všechno“ ukazuje a co udělá ťuknutí. */
export type ExportControl = {
  readonly status: string | undefined;
  readonly action: string;
  readonly busy: boolean;
  readonly disabled: boolean;
  /** Proč to neprošlo (i bez sítě), nebo `null`. */
  readonly problem: string | null;
  readonly press: () => void;
};

/**
 * Export dat firmy `companyId` na kartě v Šuplíku (#1623). Stav drží server: karta čte poslední
 * export, dokud se připravuje, čte ho znovu, takže druhé ťuknutí ani návrat na obrazovku nový
 * export nezaloží. Nic nečeká ve frontě (ADR 0043): bez sítě tlačítko nejde ťuknout.
 */
export function useCompanyExport(companyId: string): ExportControl {
  const { api } = useServices();
  const online = useOnline();
  const client = useQueryClient();
  const source = useMemo(() => apiExportSource(api, companyId), [api, companyId]);
  const key = useDrawerKey(companyId, EXPORT);
  const { data, loading, failure, retry } = useDrawerRead(companyId, EXPORT, source.latest, {
    readAgainIn: (read) => (read?.latest?.state === 'preparing' ? EXPORT_POLL_MS : false),
  });
  const start = useIdempotentMutation(source.start);
  const sharing = useShareExport(source, key);

  // Bez prvního čtení se neví, jestli hotový export už neleží: ťuknutí jen čte znovu.
  const found = data?.latest;
  const view = found ? exportViews[found.state](found) : noExportView;
  const unread = data === null;

  const steps: Record<ExportStep, () => void> = {
    share: () => void sharing.share(),
    start: () => {
      // Chyba staršího stažení k novému exportu nepatří a přebila by chybu spuštění.
      sharing.forgetProblem();
      start.mutate(undefined, {
        onSuccess: async (started) => {
          // Rozběhnuté čtení by novější stav přepsalo starším.
          await client.cancelQueries({ queryKey: key });
          client.setQueryData<LatestExport>(key, { latest: started });
        },
      });
    },
    wait: () => undefined,
  };

  return {
    status: view.status,
    action: unread && !loading ? drawerTexts.retry : view.action,
    busy: (unread && loading) || view.step === 'wait' || start.isPending || sharing.busy,
    disabled: !online,
    problem: online ? (sharing.problem ?? (isRejection(start.error) ? start.error.message : null) ?? failure) : exportTexts.offline,
    press: () => (unread ? retry() : steps[view.step]()),
  };
}
