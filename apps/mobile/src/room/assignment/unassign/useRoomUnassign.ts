import { useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { asRejection, isCode, isTemporaryFailure } from '@/api/rejection';
import type { ReturnableRoom, Unassignment, UnassignSource } from './unassignSource';

/** Kde vrácení je: výběr z víc přiřazení, potvrzení s náhledem, hotovo, nebo už vráceno jinde. */
export type UnassignStep =
  | { readonly kind: 'choose' }
  | {
      readonly kind: 'confirm';
      readonly roomId: string;
      /** Co vrácení udělá podle serveru; bez něj potvrdit nejde. */
      readonly preview: Unassignment | null;
      /** Proč se náhled nenačetl nebo vrácení neprošlo. */
      readonly failure: string | null;
      readonly busy: boolean;
    }
  | { readonly kind: 'done'; readonly result: Unassignment }
  | { readonly kind: 'gone'; readonly roomId: string };

export type UnassignState = {
  readonly open: boolean;
  readonly step: UnassignStep;
  /** Vrácení se odesílá, i když je list zavřený. */
  readonly busy: boolean;
  readonly show: (rooms: readonly ReturnableRoom[]) => void;
  readonly choose: (roomId: string) => void;
  readonly retry: () => void;
  readonly confirm: () => void;
  readonly close: () => void;
  /** Znovu otevře list s běžícím vrácením: proč teď z místnosti nejde odejít. */
  readonly explainBusy: () => void;
};

/**
 * Vrácení chybného přiřazení (#479): náhled ze serveru, potvrzení a výsledek ze serveru. Všechno je
 * online (ADR 0043). Po výpadku nebo chybě serveru vrácení možná proběhlo: potvrzení znovu nese tentýž
 * klíč a dostane původní výsledek. Nový náhled je nová akce. Běžící vrácení doběhne i se zavřeným
 * listem a pak ho otevře s výsledkem, ať se nic nestane potichu. Po vrácení (i když ho mezitím udělal
 * někdo jiný) `onReturned` dostane ID vrácené místnosti a načte, co je vidět, znovu.
 */
export function useRoomUnassign(source: UnassignSource, newKey: () => string, onReturned: (roomId: string) => void): UnassignState {
  const [open, setOpen] = useState(false);
  const [step, setStep] = useState<UnassignStep>({ kind: 'choose' });
  const [write] = useState(() => new IdempotentWrite(newKey));
  const running = useRef(false);
  /** Poslední čtení náhledu: odpověď staršího už neplatí. */
  const reading = useRef(0);

  const failed = (error: unknown, confirming: Extract<UnassignStep, { kind: 'confirm' }>) => {
    const rejection = asRejection(error);
    if (isCode(rejection.code, 'room_not_assigned')) {
      setStep({ kind: 'gone', roomId: confirming.roomId });
      onReturned(confirming.roomId);
    } else {
      setStep({ ...confirming, busy: false, failure: rejection.message });
    }

    return rejection;
  };

  const read = async (roomId: string) => {
    const current = ++reading.current;
    const confirming = { kind: 'confirm', roomId, preview: null, failure: null, busy: false } as const;
    write.reset();
    setStep(confirming);
    try {
      const preview = await source.preview(roomId);
      if (current === reading.current) setStep({ ...confirming, preview });
    } catch (error) {
      if (current === reading.current) failed(error, confirming);
    }
  };

  const unassign = async (confirming: Extract<UnassignStep, { kind: 'confirm' }>) => {
    if (running.current) return;
    running.current = true;
    setStep({ ...confirming, busy: true, failure: null });
    try {
      const result = await write.run((key) => source.unassign(confirming.roomId, key.headers()));
      setStep({ kind: 'done', result });
      onReturned(confirming.roomId);
    } catch (error) {
      if (!isTemporaryFailure(failed(error, confirming))) write.reset();
    } finally {
      running.current = false;
      setOpen(true);
    }
  };

  return {
    open,
    step,
    busy: step.kind === 'confirm' && step.busy,
    show: (rooms) => {
      setOpen(true);
      if (running.current) return;
      const [only, ...others] = rooms;
      if (only !== undefined && others.length === 0) void read(only.id);
      else setStep({ kind: 'choose' });
    },
    choose: (roomId) => void read(roomId),
    retry: () => {
      if (step.kind === 'confirm') void read(step.roomId);
    },
    confirm: () => {
      if (step.kind === 'confirm' && step.preview !== null) void unassign(step);
    },
    close: () => {
      setOpen(false);
      reading.current++;
    },
    explainBusy: () => setOpen(true),
  };
}
