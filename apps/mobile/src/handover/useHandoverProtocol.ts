import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useIdempotentMutation } from '@/api/idempotency/useIdempotentMutation';
import { isRejection, isTemporaryFailure } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useRecordDetail } from '@/drawer/records/detail/useRecordDetail';
import { useDrawerKey, type DrawerRead } from '@/drawer/source/useDrawerRead';
import { useServices } from '@/services/ServicesContext';
import { emptySignature, hasInk, type Signature } from '@/ui/controls/signaturePad/strokes';
import { signaturePng } from './signature/signaturePng';
import { signHandoverProtocol, type HandoverProtocol } from './signature/signHandoverProtocol';

export type HandoverProtocolState = {
  /** Protokol a stav jeho čtení. */
  readonly read: DrawerRead<HandoverProtocol>;
  /** Co je na ploše podpisu. */
  readonly signature: Signature;
  /** Zákazník dokreslil tah. */
  readonly draw: (signature: Signature) => void;
  /** Smaže plochu, zákazník se podepíše znovu. */
  readonly clear: () => void;
  /** Uloží podpis k protokolu; bez čáry na ploše, bez připojení a během ukládání nic nepošle. */
  readonly save: () => void;
  /** Výhrada, kterou zákazník při podpisu připsal k těm v protokolu. */
  readonly note: string;
  readonly writeNote: (note: string) => void;
  /** Kolik znaků se do výhrady ještě vejde. */
  readonly noteLimit: number;
  readonly saving: boolean;
  readonly online: boolean;
  /** Věta serveru, proč se podpis neuložil, nebo věta o výpadku spojení; jinak `null`. */
  readonly failure: string | null;
  /** Text protokolu se po podpisu změnil, podpis z plochy proto zmizel. */
  readonly changed: boolean;
  /** Podpis se uložil teď, na téhle obrazovce. */
  readonly justSigned: boolean;
};

/** Nejdelší výhrady, které server přijme (`HandoverContent::MAX_TEXT`). */
const LONGEST_RESERVATIONS = 5000;

/** Podpis a znění, nad kterým vznikl: verze protokolu a připsaná výhrada. */
type Drawn = { readonly signature: Signature; readonly version: number | undefined; readonly note: string };

/** Celé znění výhrad i s připsanou; `null`, když zákazník nic nepřipsal a v protokolu zůstanou, jak jsou. */
const withNote = (reservations: string | null, note: string): string | null => (note === '' ? null : [reservations, note].filter((part) => part !== null).join('\n'));

/**
 * Předávací protokol `protocolId` firmy `companyId` a podpis zákazníka prstem (#280). Čte se jako všechno ze Šuplíku
 * (bez signálu zůstane, co už přišlo). Uložení pošle obrázek podpisu s verzí protokolu, kterou zákazník viděl;
 * podepsaný protokol z odpovědi nahradí ten načtený a Šuplík se přečte znovu, protože podpis zakázku dokončil.
 * Podpis platí jen pro znění, nad kterým vznikl: změní-li se protokol na serveru nebo připsaná výhrada, z plochy
 * zmizí a zákazník se podepíše znovu. Opakování po výpadku sítě nese stejný idempotenční klíč i stejné tělo; nový tah,
 * smazání nebo jiná výhrada je nová akce s novým klíčem. Odmítnutí, které opakování nespraví (už podepsáno, protokol se změnil), protokol
 * přečte znovu, ať obrazovka ukazuje, jak je. Nic nečeká ve frontě (ADR 0043).
 */
export function useHandoverProtocol(companyId: string, protocolId: string): HandoverProtocolState {
  const { api } = useServices();
  const tail = ['handover-protocol', protocolId];
  const read = useRecordDetail(companyId, tail, (client) => client.GET('/companies/{company}/handover-protocols/{protocol}', { params: { path: { company: companyId, protocol: protocolId } } }));
  const protocolKey = useDrawerKey(companyId, tail);
  const drawerKey = useDrawerKey(companyId, []);
  const queryClient = useQueryClient();
  const online = useOnline();
  const [drawn, setDrawn] = useState<Drawn | null>(null);
  const [note, setNote] = useState('');
  const [justSigned, setJustSigned] = useState(false);
  const { mutate, isPending, error, reset, resetKey } = useIdempotentMutation((key, input: { version: number; reservations: string | null; signature: Signature }) =>
    signHandoverProtocol(api, companyId, protocolId, { version: input.version, reservations: input.reservations, png: signaturePng(input.signature) }, key),
  );
  const version = read.data?.version;
  const reservations = read.data?.reservations ?? null;
  const { retry } = read;
  const added = note.trim();
  const current = drawn !== null && drawn.version === version && drawn.note === added;
  const signature = current ? drawn.signature : emptySignature;

  // Odmítnutí, které se samo nezmění, říká, že protokol už vypadá jinak, než co je na obrazovce.
  useEffect(() => {
    if (isRejection(error) && !isTemporaryFailure(error)) retry();
  }, [error, retry]);

  // Během ukládání se nic nemění: `reset` uprostřed požadavku by zahodil jeho výsledek.
  const startOver = (change: () => void) => {
    if (isPending) return;
    change();
    resetKey();
    reset();
  };
  const draw = (next: Signature) => startOver(() => setDrawn({ signature: next, version, note: added }));

  return {
    read,
    signature,
    draw,
    clear: () => draw(emptySignature),
    save: () => {
      if (version === undefined || !hasInk(signature) || !online) return;
      mutate(
        { version, reservations: withNote(reservations, added), signature },
        {
          onSuccess: (signed) => {
            setJustSigned(true);
            queryClient.setQueryData(protocolKey, signed);
            void queryClient.invalidateQueries({ queryKey: drawerKey });
          },
        },
      );
    },
    note,
    writeNote: (next) => startOver(() => setNote(next)),
    noteLimit: Math.max(0, LONGEST_RESERVATIONS - (reservations === null ? 0 : reservations.length + 1)),
    saving: isPending,
    online,
    failure: isRejection(error) ? error.message : null,
    changed: drawn !== null && !current && hasInk(drawn.signature),
    justSigned,
  };
}
