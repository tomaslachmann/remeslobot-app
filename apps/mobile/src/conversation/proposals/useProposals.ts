import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isRejection, networkFailure, rejectionOf } from '@/api/rejection';
import { isOnline } from '@/connectivity/onlineSignal';
import { useFailuresInView } from '@/conversation/failures/useFailuresInView';
import { useServices } from '@/services/ServicesContext';
import { announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import type { ProposalState } from './conversationProposals';
import type { PreviewAgreements } from './agreements/useAgreementCard';
import type { CardLine, RevisedCard } from './lines/cardLines';
import type { OpenProposal, ProposalChoice } from './proposalModule';
import { apiProposalSource, proposalsKey } from './proposalSource';
import { proposalTexts } from './proposalTexts';
import { useExplainVanished } from './superseded/useExplainVanished';
import type { DayTraces } from './superseded/useSupersededToday';
import type { ReaderGender } from '@/session/useReaderGender';

/**
 * Jak často se seznam obnoví, když je aplikace vpředu; v pozadí se neobnovuje (`focusManager`). Nový
 * návrh mimo rozhovor hlásí událost `proposal_raised`, stažení, nabídku zrušení ani vyřízení kolegou
 * ale ne a stream nic nezaručuje: zpráva se může ztratit. Obnova proto zůstává.
 */
const PROPOSALS_REFRESH_MS = 30_000;

/** Co `decide` dělá jinak než u odpovědi: věta po úspěchu (`null`: karta zůstává) a věta po konfliktu 409. */
type DecideOptions = { readonly outcomeOf?: (result: unknown) => string | null; readonly conflict?: string };

const IDLE: ProposalState = { busy: null, failure: null, outcome: null };

/** Rozepsané rozhodnutí: opakování téže volby nese stejný klíč, jiná volba je nová akce. */
type PendingChoice = { readonly content: string; readonly write: IdempotentWrite; running: boolean };

/** Co potřebuje řádek rozhovoru, aby kartu návrhu vykreslil. */
export type ProposalCards = {
  readonly stateOf: (proposalId: string) => ProposalState;
  readonly choose: (proposal: OpenProposal, choice: ProposalChoice) => void;
  /**
   * Odpověď z lišty ke kartě (7j): `true`, když ji server vzal; jinak text zůstává tomu, kdo ho psal.
   * Bez signálu a během jiné rozběhlé odpovědi na kartu nezačne a vrátí hned `false`, jako `send`
   * zprávy (`useComposer`): text z lišty pak vůbec neodejde. Bez signálu karta řekne proč (ADR 0043).
   */
  readonly answer: (proposal: OpenProposal, choice: ProposalChoice) => Promise<boolean> | false;
  /** Karta dohod po výběru, který ještě neodešel (#2538). */
  readonly preview: PreviewAgreements;
  /**
   * Přepsané položky karty (#1510): `true`, když je server vzal. Karta se nahradí novou z obnoveného výpisu, stará
   * se složí do stopy; konflikt (položky mezitím změnila Bára) načte aktuální kartu. Jiné odmítnutí řekne karta pod sebou.
   */
  readonly revise: (proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[]) => Promise<boolean> | false;
};

/** Věta o výsledku úpravy: nová karta, nebo důvody, proč doklad teď vystavit ani poslat nejde (faktura i nabídka). */
const revisedOutcome = ({ blockers }: RevisedCard) => (blockers.length === 0 ? proposalTexts.lines.edit.saved : proposalTexts.lines.edit.blocked(blockers.map(({ reason }) => reason).join(' ')));

/**
 * Otevřené návrhy z TanStack Query a rozhodnutí o nich. `newestSeq` je nejnovější záznam rozhovoru
 * (`null`, dokud se nenačte): každý nový záznam může být místo návrhu nebo jeho vyřízení, seznam se
 * proto načte znovu. `today` je dnešek firmy (`null`, dokud se nenačte). Klíče a stavy jsou tady, ne
 * v kartě: seznam kartu mimo obrazovku odpojí a opakování musí nést stejný klíč i po návratu. Samo se
 * opakuje jen rozběhnuté odeslání přerušené výpadkem (`interruptedWriteRetry`), nic nečeká ve frontě
 * (ADR 0043). `focused`: rozhovor je vidět; pod místností čtečka o návrzích mlčí a výsledek i neúspěch řekne po návratu. `supersededToday`: nahrazené otázky a karty vyřízené dneška
 * ze serveru, odpověď na to, proč zmizel návrh, na který výpis neukazuje. `onExecuted`: karta vyřízená odsud doběhla; její
 * provedení mohlo přepsat i starší záznamy (výmaz člověka, #1569), které dočítání po `seq` nevidí. `forgotten`: tahy se smazaným obsahem.
 */
export function useProposals(userId: string, companyId: string, newestSeq: number | null, today: string | null, focused: boolean, supersededToday: () => Promise<DayTraces>, onExecuted: () => void, forgotten: ReadonlySet<string>, reader: ReaderGender = null) {
  const { api, newUuid, signer, signingKey, sha256Hex, biometricLock } = useServices();
  const client = useQueryClient();
  const source = useMemo(() => apiProposalSource(api, companyId, { signer, signingKey, sha256Hex, biometricLock }), [api, companyId, signer, signingKey, sha256Hex, biometricLock]);
  const key = useMemo(() => proposalsKey(userId, companyId), [userId, companyId]);
  const open = useQuery({ queryKey: key, queryFn: source.open, refetchInterval: PROPOSALS_REFRESH_MS });
  const [states, setStates] = useState<ReadonlyMap<string, ProposalState>>(new Map());
  // Návrh, který ze seznamu serveru zmizel, ale jeho karta nebo stopa v rozhovoru zůstává.
  const [kept, setKept] = useState<ReadonlyMap<string, OpenProposal>>(new Map());
  const [opening, setOpening] = useState<ReadonlySet<string> | null>(null);
  if (opening === null && open.data) setOpening(new Set(open.data.map(({ id }) => id)));
  const [keptDay, setKeptDay] = useState(today);
  const [seenForgotten, setSeenForgotten] = useState<ReadonlySet<string>>(new Set());
  // Vyřízená karta, kterou výpis už nevrací, se zahodí, stejně jako po restartu aplikace. Co seznam ještě
  // vrací, zůstane: bez `kept` by se vrátilo jako čekající a po zmizení ze seznamu falešně ohlásilo „Už
  // vyřízeno.“. Karta bez výsledku (rozběhlá odpověď) vyřízená není.
  const resolved = () => [...kept.keys()].filter((id) => (states.get(id) ?? IDLE).outcome !== null && !open.data?.some((proposal) => proposal.id === id));
  const drop = (ids: readonly string[]) => setKept((current) => new Map([...current].filter(([id]) => !ids.includes(id))));
  // Nový den: stopa by skočila na začátek nového dneška.
  if (today !== null && today !== keptDay) {
    setKeptDay(today);
    drop(resolved());
  }
  // Přibyl smazaný obsah (#1569): zahodí se jednou i s textem odpovědi, ať se týkal kterékoli karty; z výsledku
  // zbude jen prázdné „vyřízeno“. Co se vyřídí potom (i karta smazaného tahu, která dál čeká), svou stopu má.
  if ([...forgotten].some((id) => !seenForgotten.has(id))) {
    setSeenForgotten(new Set([...seenForgotten, ...forgotten]));
    const ids = resolved();
    drop(ids);
    setStates((current) => new Map([...current].map(([id, state]) => [id, ids.includes(id) ? { ...IDLE, outcome: '' } : state])));
  }
  const pending = useRef(new Map<string, PendingChoice>());
  const verdicts = useRef(new Map<string, string>());
  const shown = useRef(new Set<string>());
  const lastSeq = useRef(newestSeq);
  const lastOpen = useRef<readonly OpenProposal[]>([]);
  const saidOutcomes = useRef(new Set<string>());
  // Karty, které odsud vyřídil a o jejichž provedení den ještě neví (#1508); viz efekt níž.
  const awaitingOutcome = useRef(new Set<string>());

  useEffect(() => {
    const previous = lastSeq.current;
    lastSeq.current = newestSeq;
    if (previous !== null && previous !== newestSeq) void client.invalidateQueries({ queryKey: key });
  }, [client, key, newestSeq]);

  /** Karty právě na obrazovce: jen o nich má smysl říct, že je vyřídil někdo jiný. */
  const noteShown = useCallback((onScreen: readonly OpenProposal[]) => onScreen.forEach(({ id }) => shown.current.add(id)), []);

  // Vyřízená karta už nová není: čtečka se odloženým ohlášením nesmí ptát na něco, co je hotové.
  const isNew = useCallback((proposalId: string) => opening !== null && !opening.has(proposalId) && !kept.has(proposalId), [kept, opening]);

  const update = useCallback((id: string, state: ProposalState) => setStates((current) => new Map(current).set(id, state)), []);

  const keep = useCallback((proposal: OpenProposal) => setKept((current) => new Map(current).set(proposal.id, proposal)), []);

  const settle = useCallback(
    (proposal: OpenProposal, outcome: string) => {
      keep(proposal);
      update(proposal.id, { ...IDLE, outcome });
    },
    [keep, update],
  );

  // Co ťuknutí vrátilo, platí a zjištěné to nepřepíše. Během rozběhlé odpovědi zjištěné počká
  // (`verdicts`): odpověď ho použije, když sama neuspěje, jinak by stažená otázka zůstala živá.
  const conclude = useCallback((proposal: OpenProposal, outcome: string) => {
    if (pending.current.get(proposal.id)?.running) verdicts.current.set(proposal.id, outcome);
    else setStates((current) => ((current.get(proposal.id) ?? IDLE).outcome === null ? new Map(current).set(proposal.id, { ...IDLE, outcome }) : current));
  }, []);
  const awaitOutcome = useCallback((proposalId: string) => void awaitingOutcome.current.add(proposalId), []);
  const explainVanished = useExplainVanished(supersededToday, conclude, open.dataUpdatedAt, awaitOutcome, reader);

  // Provedení vyřízené karty běží na serveru na pozadí; co z něj vzešlo (vystavený doklad, #1508), nese až den
  // (`decided_proposals`). S novým záznamem nebo obnovou výpisu se den přečte znovu, dokud o každé takové kartě neví, jak dopadla.
  // Karta, kterou dnešek nenese (vyřízená před půlnocí), se dál nečeká: dnešek se o ní nedozví (doklad přinese včerejšek po restartu).
  useEffect(() => {
    if (awaitingOutcome.current.size === 0) return;
    void supersededToday().then(
      ({ decided }) =>
        awaitingOutcome.current.forEach((id) => {
          const decision = decided.find(({ proposal_id: proposalId }) => proposalId === id);
          if (decision !== undefined && decision.outcome === null) return;
          awaitingOutcome.current.delete(id);
          onExecuted();
        }),
      () => undefined,
    );
  }, [newestSeq, onExecuted, open.dataUpdatedAt, supersededToday]);

  // Výsledek ze stavu, ne přímo z `settle`: odpověď může doběhnout, když je rozhovor překrytý místností.
  // Po návratu se řadí za rozběhlou řeč a poslední věta z překrytí za něj (`useSentenceAnnouncement`).
  useEffect(() => {
    if (!focused) return;
    states.forEach(({ outcome }, id) => {
      if (!outcome || saidOutcomes.current.has(id)) return;
      saidOutcomes.current.add(id);
      announceAfterSpeech(outcome);
    });
  }, [focused, states]);

  // Návrh, který ze seznamu zmizel, vyřídil někdo jiný nebo server vyřizuje odpověď odsud. Rozběhlá
  // odpověď se dokončí na kartě a řekne výsledek sama. Karta, která se ukázala, to řekne, nezmizí
  // potichu; co se neukázalo (neznámý druh, držená karta), nemá o čem mluvit. Co už výsledek řeklo,
  // ho neříká znovu: stopa zahozená při změně dne se tu nesmí vrátit jako „Už vyřízeno.“. Když na
  // zmizelý návrh ukazuje nástupce, je nahrazený; jinak karta počká na odpověď `explainVanished`.
  useEffect(() => {
    if (open.data === undefined) return;
    const still = new Set(open.data.map(({ id }) => id));
    const replaced = new Set(open.data.flatMap(({ supersedes_id: supersedesId }) => supersedesId ?? []));
    const unexplained: OpenProposal[] = [];
    lastOpen.current
      .filter(({ id, turn_id: turnId }) => !still.has(id) && !kept.has(id) && (states.get(id) ?? IDLE).outcome === null && !(turnId !== null && forgotten.has(turnId)))
      .forEach((proposal) => {
        // Oznámení, které jen informuje, nikdo nevyřizuje: zestárlo nebo zmizelo jinde, o tom se nemluví (#1825).
        if (proposal.informs_only) return;
        if (pending.current.get(proposal.id)?.running) keep(proposal);
        else if (shown.current.has(proposal.id) && replaced.has(proposal.id)) settle(proposal, proposalTexts.replaced);
        else if (shown.current.has(proposal.id)) unexplained.push(proposal);
      });
    lastOpen.current = open.data;
    if (unexplained.length === 0) return;
    unexplained.forEach(keep);
    explainVanished(unexplained);
  }, [explainVanished, forgotten, keep, kept, open.data, settle, states]);

  const decide = useCallback(
    async (proposal: OpenProposal, { label, send, answer, outcome: afterwards }: ProposalChoice, { outcomeOf = () => afterwards ?? proposalTexts.answered(label), conflict }: DecideOptions = {}): Promise<boolean> => {
      const previous = pending.current.get(proposal.id);
      if (previous?.running) return false;
      // Klíč patří obsahu odpovědi, ne popisku: „Poslat zítra v 8:00“ říká každý den jiný čas (#2550).
      const content = JSON.stringify([label, answer]);
      const choice = previous?.content === content ? previous : { content, write: new IdempotentWrite(newUuid), running: false };
      pending.current.set(proposal.id, choice);
      choice.running = true;
      update(proposal.id, { ...IDLE, busy: label });
      try {
        const result = await choice.write.run((requestKey) => send(source.target(proposal), requestKey.headers()));
        const outcome = outcomeOf(result);
        if (outcome === null) update(proposal.id, IDLE);
        else settle(proposal, outcome);
        // Jen odpověď (úprava položek kartu nevyřizuje).
        if (answer !== undefined) awaitOutcome(proposal.id);
        void client.invalidateQueries({ queryKey: key });

        return true;
      } catch (error) {
        const { code, message, status, successorId } = isRejection(error) ? error : rejectionOf(error);
        if (conflict !== undefined && status === 409) {
          // Karta je zastaralá (nahradila ji Bára nebo jiný telefon): složí se do stopy s vysvětlením a aktuální přijde z výpisu.
          settle(proposal, conflict);
          void client.invalidateQueries({ queryKey: key });
        } else if (code === 'already_decided') {
          // Nástupce přinese obnovený seznam jako novou kartu. Odpověď se k němu nepřenáší a text
          // rozepsaný v liště je její věc, tady se ho nic nedotkne.
          if (successorId !== undefined) settle(proposal, proposalTexts.replaced);
          else {
            // Která volba platí, ví den (`decided_proposals`): stopa je stejná, jako když karta zmizí z výpisu dřív,
            // než na ni řemeslník ťukne (#699).
            keep(proposal);
            update(proposal.id, IDLE);
            explainVanished([proposal]);
          }
          void client.invalidateQueries({ queryKey: key });
        } else {
          const verdict = verdicts.current.get(proposal.id);
          if (verdict === undefined) {
            update(proposal.id, { ...IDLE, failure: message });
            // Server odpověď odmítl podle novějšího stavu, než jaký karta ukazuje (třeba změněných dohod, #2470).
            if (status === 422) void client.invalidateQueries({ queryKey: key });
            // Návrh zmizel během odpovědi a nikdo se neptal proč: nahrazený by zůstal živý i po dalších obnovách
            // výpisu. „Už vyřízeno.“ se tu neříká: mohla ho vyřídit tahle odpověď a opakování se stejným klíčem to zjistí.
            if (!lastOpen.current.some(({ id }) => id === proposal.id)) explainVanished([proposal], null);
          } else settle(proposal, verdict);
        }

        return false;
      } finally {
        choice.running = false;
        verdicts.current.delete(proposal.id);
      }
    },
    [awaitOutcome, client, explainVanished, keep, key, newUuid, settle, source, update],
  );

  // Úprava položek karty (#1510) jde stejnou cestou jako odpověď: klíč, běh, výsledky zmizelé karty i `already_decided` jsou jedno místo.
  const revise = useCallback(
    (proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[]) => {
      const edit = proposalTexts.lines.edit;
      // Označení nese i obsah úpravy: opakování téže nese stejný klíč, jiné položky jsou nová akce.
      const choice: ProposalChoice = { label: JSON.stringify([edit.save, expectedVersion, lines]), send: (_target, requestKey) => source.reviseLines(proposal, expectedVersion, lines, requestKey) };
      // Táž karta (položky beze změny) zůstává; jinak se stará složí do stopy a nová přijde z výpisu.
      const outcomeOf = (revised: unknown) => ((revised as RevisedCard).proposal_id === proposal.id ? null : revisedOutcome(revised as RevisedCard));

      return decide(proposal, choice, { outcomeOf, conflict: edit.conflict });
    },
    [decide, source],
  );

  const proposals = useMemo(() => {
    const waiting = (open.data ?? []).filter(({ id }) => !kept.has(id));

    // `sort` na vlastní kopii: Hermes v aplikaci `toSorted` nemá, testy na Node to neodhalí.
    // Stejná sekunda: rozhodne `id`, jinak by se karty po ťuknutí prohodily (vyřízená jde v kopii za čekající).
    return [...waiting, ...kept.values()].sort((a, b) => a.created_at.localeCompare(b.created_at) || a.id.localeCompare(b.id));
  }, [kept, open.data]);

  const failures = useFailuresInView(
    [...states].flatMap(([id, { failure }]) => (failure === null ? [] : [[id, failure] as const])),
    focused,
  );

  const cards: ProposalCards = {
    stateOf: (proposalId) => {
      const state = states.get(proposalId) ?? IDLE;

      return state.failure === null || failures.has(proposalId) ? state : { ...state, failure: null };
    },
    choose: (proposal, choice) => void decide(proposal, choice),
    answer: (proposal, choice) => {
      if (pending.current.get(proposal.id)?.running) return false;
      if (isOnline()) return decide(proposal, choice);
      update(proposal.id, { ...IDLE, failure: networkFailure.message });

      return false;
    },
    preview: source.previewAgreements,
    revise: (proposal, expectedVersion, lines) => {
      if (pending.current.get(proposal.id)?.running) return false;
      if (isOnline()) return revise(proposal, expectedVersion, lines);
      update(proposal.id, { ...IDLE, failure: networkFailure.message });

      return false;
    },
  };

  return {
    /** Návrhy k ukázání od nejstaršího, i ty, které se právě vyřídily. */
    proposals,
    /** Návrh přišel až po otevření rozhovoru. */
    isNew,
    cards,
    noteShown,
    /** Proč se seznam nenačetl; s poslední známou kopií se neukazuje, obnoví se sám. */
    error: open.data === undefined && open.error ? rejectionOf(open.error).message : null,
  };
}
