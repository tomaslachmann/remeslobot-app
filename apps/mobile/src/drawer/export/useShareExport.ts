import { useQueryClient, type QueryKey } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { isRejection } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import type { LatestExport } from './exportSource';
import { exportTexts } from './exportTexts';

/**
 * Stažení a sdílení hotového exportu. Před stažením se stav a podepsaný odkaz čtou znovu, takže
 * export, který mezitím vypršel, kartu jen přepne na „Připravit znovu“ a nic se nestahuje.
 */
export function useShareExport(source: { latest: () => Promise<LatestExport> }, key: QueryKey) {
  const { archiveSharer, session } = useServices();
  const client = useQueryClient();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const running = useRef(false);

  const share = async () => {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    setProblem(null);
    try {
      const fresh = await source.latest();
      client.setQueryData<LatestExport>(key, fresh);
      const url = fresh.latest?.state === 'ready' ? fresh.latest.download_url : null;
      if (url === null) return;
      // Nativní chyby Expo mají `code` i `message` jako odmítnutí serveru, proto vlastní `catch`.
      await archiveSharer.share(url, { Authorization: `Bearer ${session.token() ?? ''}` }).catch(() => {
        setProblem(exportTexts.downloadFailed);
        void client.invalidateQueries({ queryKey: key });
      });
    } catch (error) {
      setProblem(isRejection(error) ? error.message : exportTexts.downloadFailed);
    } finally {
      running.current = false;
      setBusy(false);
    }
  };

  return { share, busy, problem, forgetProblem: () => setProblem(null) };
}
