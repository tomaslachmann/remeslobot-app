import { useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isCode, isRejection, isTemporaryFailure, rejectionOf, type Rejection } from '@/api/rejection';
import { hasText } from '@/ui/bar/field/hasText';
import type { AssignedRoom } from './assignmentReport';
import { assignableName, type AssignablePerson, type AssignmentSource } from './assignmentSource';

/** Co běží: přiřazení člověka s tímhle ID, nebo založení nového (`NEW_PERSON`). */
export const NEW_PERSON = 'new';

/** Co volba přiřazení ukazuje a co jde udělat (#477). */
export type AssignmentState = {
  readonly open: boolean;
  /** Lidé firmy; `null`, dokud nepřišla první stránka. */
  readonly people: readonly AssignablePerson[] | null;
  readonly hasMore: boolean;
  readonly loadingPeople: boolean;
  /** Proč se lidé nenačetli. */
  readonly peopleFailure: string | null;
  /** Jméno nového člověka v poli. */
  readonly name: string;
  readonly canCreate: boolean;
  /** Komu se právě přiřazuje (ID, nebo `NEW_PERSON`); `null`, když nic neběží. */
  readonly busy: string | null;
  /** Proč poslední přiřazení neprošlo. */
  readonly failure: string | null;
  /** Věta serveru, že místnost mezitím přiřadil někdo jiný; zůstane, dokud ji řemeslník neodklepne. */
  readonly conflict: string | null;
  /** Hotové přiřazení, o kterém Bára mluví, dokud ho řemeslník neodklepne. */
  readonly assigned: AssignedRoom | null;
  readonly show: () => void;
  readonly close: () => void;
  readonly more: () => void;
  readonly retryPeople: () => void;
  readonly choose: (person: AssignablePerson) => void;
  readonly changeName: (name: string) => void;
  readonly create: () => void;
  readonly dismiss: () => void;
  readonly dismissConflict: () => void;
};

const asRejection = (error: unknown): Rejection => (isRejection(error) ? error : rejectionOf(error));

/**
 * Přiřazení místnosti bez člověka (#477): vybrat člověka firmy, nebo založit nového a přiřadit mu
 * ji. Všechno je online (ADR 0043). Po výpadku nebo chybě serveru akce možná proběhla: opakování
 * téhož nese tentýž klíč, odmítnutí klíč obnoví. Založený člověk se pamatuje pod jménem, ať opakované
 * přiřazení nezaloží druhého. Po přiřazení (i když ho mezitím udělal někdo jiný) `onAssigned`
 * načte místnost znovu; ta pak člověka má a volba zmizí.
 */
export function useRoomAssignment(source: AssignmentSource, newKey: () => string, onAssigned: () => void): AssignmentState {
  const [open, setOpen] = useState(false);
  const [people, setPeople] = useState<readonly AssignablePerson[] | null>(null);
  const [nextAfter, setNextAfter] = useState<string | null>(null);
  const [loadingPeople, setLoadingPeople] = useState(false);
  const [peopleFailure, setPeopleFailure] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [failure, setFailure] = useState<string | null>(null);
  const [conflict, setConflict] = useState<string | null>(null);
  const [assigned, setAssigned] = useState<AssignedRoom | null>(null);
  const [assignWrite] = useState(() => new IdempotentWrite(newKey));
  const [createWrite] = useState(() => new IdempotentWrite(newKey));
  const reading = useRef(false);
  const running = useRef(false);
  const assigningTo = useRef<string | null>(null);
  const creating = useRef<string | null>(null);
  const created = useRef<{ readonly name: string; readonly id: string } | null>(null);

  const read = async (after: string | null) => {
    if (reading.current) return;
    reading.current = true;
    setLoadingPeople(true);
    setPeopleFailure(null);
    try {
      const page = await source.people(after);
      setPeople((current) => (after === null ? page.people : [...(current ?? []), ...page.people]));
      setNextAfter(page.next_after);
    } catch (error) {
      setPeopleFailure(asRejection(error).message);
    } finally {
      reading.current = false;
      setLoadingPeople(false);
    }
  };

  const assign = async (personId: string, shownName: string) => {
    if (assigningTo.current !== personId) assignWrite.reset();
    assigningTo.current = personId;
    const result = await assignWrite.run((key) => source.assign(personId, key.headers()));
    assigningTo.current = null;
    created.current = null;
    setAssigned({ name: shownName, result });
    setOpen(false);
    setName('');
    onAssigned();
  };

  const attempt = async (as: string, work: () => Promise<void>) => {
    if (running.current) return;
    running.current = true;
    setBusy(as);
    setFailure(null);
    try {
      await work();
    } catch (error) {
      const rejection = asRejection(error);
      if (!isTemporaryFailure(rejection)) {
        assignWrite.reset();
        createWrite.reset();
        assigningTo.current = null;
        creating.current = null;
      }
      if (isCode(rejection.code, 'room_already_assigned')) {
        // Po načtení má místnost člověka a list zmizí: větu ukáže panel i bez něj.
        setConflict(rejection.message);
        setOpen(false);
        onAssigned();
      } else {
        setFailure(rejection.message);
      }
    } finally {
      running.current = false;
      setBusy(null);
    }
  };

  const create = async (typed: string) => {
    if (created.current?.name !== typed) {
      if (creating.current !== typed) createWrite.reset();
      creating.current = typed;
      created.current = { name: typed, id: await createWrite.run((key) => source.createPerson(typed, key.headers())) };
      creating.current = null;
    }
    await assign(created.current.id, typed);
  };

  return {
    open,
    people,
    hasMore: nextAfter !== null,
    loadingPeople,
    peopleFailure,
    name,
    canCreate: hasText(name) && busy === null,
    busy,
    failure,
    conflict,
    assigned,
    show: () => {
      setOpen(true);
      if (people === null) void read(null);
    },
    // Chyba, kterou list ukazoval, je viděná; ta, co přišla po zavření, zůstane k novému otevření.
    close: () => {
      setOpen(false);
      setFailure(null);
    },
    more: () => void read(nextAfter),
    retryPeople: () => void read(people === null ? null : nextAfter),
    choose: (person) => void attempt(person.id, () => assign(person.id, assignableName(person))),
    changeName: setName,
    create: () => {
      const typed = name.trim();
      if (typed !== '') void attempt(NEW_PERSON, () => create(typed));
    },
    dismiss: () => setAssigned(null),
    dismissConflict: () => setConflict(null),
  };
}
