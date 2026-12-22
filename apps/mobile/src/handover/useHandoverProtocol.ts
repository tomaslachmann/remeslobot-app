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
  readonly saving: boolean;
  readonly online: boolean;
  /** Věta serveru, proč se podpis neuložil, nebo věta o výpadku spojení; jinak `null`. */
  readonly failure: string | null;
  /** Podpis se uložil teď, na téhle obrazovce. */
  readonly justSigned: boolean;
};

/**
 * Předávací protokol `protocolId` firmy `companyId` a podpis zákazníka prstem (#280). Čte se jako všechno ze Šuplíku
 * (bez signálu zůstane, co už přišlo). Uložení pošle obrázek podpisu s verzí protokolu, kterou zákazník viděl;
 * podepsaný protokol z odpovědi nahradí ten načtený a Šuplík se přečte znovu, protože podpis zakázku dokončil.
 * Opakování po výpadku sítě nese stejný idempotenční klíč i stejné tělo; nový tah, smazání nebo jiná verze protokolu
 * je nová akce s novým klíčem. Odmítnutí, které opakování nespraví (už podepsáno, protokol se změnil), protokol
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
  const [signature, setSignature] = useState(emptySignature);
  const [justSigned, setJustSigned] = useState(false);
  const { mutate, isPending, error, reset, resetKey } = useIdempotentMutation((key, input: { version: number; signature: Signature }) =>
    signHandoverProtocol(api, companyId, protocolId, input.version, signaturePng(input.signature), key),
  );
  const version = read.data?.version;
  const { retry } = read;

  // Jiná verze protokolu je jiné tělo požadavku: klíč po výpadku sítě patří k té předchozí.
  useEffect(() => {
    resetKey();
    // `resetKey` se mění s každým renderem, vstupem je jen verze.
  }, [version]);

  // Odmítnutí, které se samo nezmění, říká, že protokol už vypadá jinak, než co je na obrazovce.
  useEffect(() => {
    if (isRejection(error) && !isTemporaryFailure(error)) retry();
  }, [error, retry]);

  const change = (next: Signature) => {
    setSignature(next);
    resetKey();
    reset();
  };

  return {
    read,
    signature,
    draw: change,
    clear: () => change(emptySignature),
    save: () => {
      if (version === undefined || !hasInk(signature) || !online) return;
      mutate(
        { version, signature },
        {
          onSuccess: (signed) => {
            setJustSigned(true);
            queryClient.setQueryData(protocolKey, signed);
            void queryClient.invalidateQueries({ queryKey: drawerKey });
          },
        },
      );
    },
    saving: isPending,
    online,
    failure: isRejection(error) ? error.message : null,
    justSigned,
  };
}
