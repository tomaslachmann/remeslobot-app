import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';
import { answer } from '@/api/answer';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useServices } from '@/services/ServicesContext';
import { hasText } from '@/ui/bar/field/hasText';
import { drawerTexts } from '../../drawerTexts';
import type { DrawerSectionModule } from '../../sections/drawerSection';
import { useKeepDrawerSearch, type DrawerSearch } from '../result/useDrawerSearch';

/** Co lišta hledání v šuplíku ukazuje a co s ní jde udělat. */
export type DrawerQuestion = {
  readonly text: string;
  readonly changeText: (text: string) => void;
  /** Pošle napsanou otázku Báře. */
  readonly send: () => void;
  /** Otázka je na cestě k Báře: věta, kterou lišta zatím říká („Hledám v Dokladech…“); jinak `null`. */
  readonly searching: string | null;
  /** Proč se poslední otázku nepovedlo poslat; text otázky zůstává v poli. */
  readonly failure: string | null;
  /** Aplikace není online: lišta nic nepřijme a hledání nejde spustit. */
  readonly disabled: boolean;
};

/**
 * Otázka Báře z lišty v šuplíku (#849): pošle ji a založené hledání předá `onStarted`, které otevře
 * výsledek. `section` je přihrádka, ve které řemeslník je; Bára hledá nejdřív tam. Bez ní se ptá
 * z celého šuplíku. Úvodní větu lišty skládá aplikace, server ji u nového hledání nemá (rozhodnutí
 * manažera v #848). Otázka odejde tak, jak je napsaná.
 *
 * Všechno je online (ADR 0043): bez signálu lišta nic nepřijme, nic nečeká ve frontě a po výpadku
 * uprostřed odeslání zůstane otázka v poli. Opakování téže otázky nese stejný idempotenční klíč,
 * takže se hledání nezaloží dvakrát; změněná otázka je nová akce. Odmítnutí má server pod klíčem
 * uložené, další pokus po něm je proto taky nová akce. Nová otázka předchozí hledání neruší.
 */
export function useDrawerQuestion(companyId: string, section: DrawerSectionModule | null, onStarted: (search: DrawerSearch) => void): DrawerQuestion {
  const { api, newUuid } = useServices();
  const online = useOnline();
  const keep = useKeepDrawerSearch(companyId);
  const [text, setText] = useState('');
  const [write] = useState(() => new IdempotentWrite(newUuid));
  const { mutate, isPending, error, reset } = useMutation({
    mutationFn: (question: string) =>
      write.run((key) =>
        answer(api.POST('/companies/{company}/drawer/searches', { params: { path: { company: companyId }, header: key.headers() }, body: { question, section: section?.name ?? null } })),
      ),
    onError: (failure) => {
      if (!isTemporaryFailure(failure)) write.reset();
    },
    throwOnError: (failure) => !isRejection(failure),
  });

  return {
    text,
    changeText: (next) => {
      setText(next);
      if (error === null) return;
      // Otázka, kterou se nepovedlo poslat, se změnila: je to nová akce s novým klíčem.
      write.reset();
      reset();
    },
    send: () => {
      if (!online || !hasText(text)) return;
      mutate(text, {
        onSuccess: (search) => {
          keep(search);
          setText('');
          onStarted(search);
        },
      });
    },
    searching: isPending ? (section?.searching ?? drawerTexts.search.searching) : null,
    failure: isRejection(error) ? error.message : null,
    disabled: !online,
  };
}
