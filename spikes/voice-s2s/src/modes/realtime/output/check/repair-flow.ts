// Co následuje po zamítnutí věty soudcem (#1045): opravná odpověď, nejvýš jedna na obrat volajícího, a když
// neprojde ani ta, šablona předání z kódu a předání hovoru (vzkaz řemeslníkovi a zavěšení). Zamítnuté položky
// se po konci odpovědi mažou z historie Realtime, aby z nich mozek dál nevycházel. Režim kontroly tu nehraje
// roli: dostane jen to, jestli zamítnutá věta mohla zaznít.
import type { ResponsePhase } from '../judge-context.ts';
import type { RejectionStop } from './modes/check-mode.ts';
import { isFinding, repairInstruction } from './repair-instructions.ts';

export type RepairDeps = {
  send(event: { type: string; [key: string]: unknown }): unknown;
  log(type: string, data: Record<string, unknown>): void;
  /** Žádná odpověď Realtime právě neběží a výstup není zavřený. */
  idle(): boolean;
  /** Instrukce relace; opravná odpověď je dostane celé a za nimi pokyn k opravě. */
  instructions(): string;
  tagNextResponse?(phase: ResponsePhase, instructions: string): void;
  /** Vysloví pevnou větu z kódu (šablonu předání). */
  say(text: string, id: string): void;
  handoffPhrase: string | null;
  /** Předání hovoru: vzkaz řemeslníkovi a zavěšení po dohrání. */
  handOff?(): void;
};

export type RejectedSentence = { responseId: string; turn: number; phase: ResponsePhase; sentence: string; reason: string };

type PendingRepair = RejectedSentence & { audible: boolean };

export function repairFlow({ send, log, idle, instructions, tagNextResponse, say, handoffPhrase, handOff }: RepairDeps) {
  const pendingDeletes = new Set<string>();
  let turn = 0;
  let repairsThisTurn = 0;
  let pending: PendingRepair | null = null;
  let silenced = false;

  function handOver(rejected: RejectedSentence): void {
    silenced = true;
    pending = null;
    log('repair_rejected_handoff', { response: rejected.responseId, phase: rejected.phase, reason: rejected.reason });
    if (handoffPhrase !== null) say(handoffPhrase, `handoff:${rejected.responseId}`);
    handOff?.();
  }

  return {
    /** Obrat volajícího; skočení do řeči ho posune a čekající oprava tím propadne. */
    get turn(): number {
      return turn;
    },
    /** Po předání už mozek v hovoru nemluví. */
    get silenced(): boolean {
      return silenced;
    },
    /** Zamítnutá položka se smaže z historie, až žádná odpověď neběží. */
    forget(itemId: string): void {
      pendingDeletes.add(itemId);
    },
    /** Zamítnutá odpověď se zastavila: oprava, předání, nebo nic (selhání soudce není nález). */
    rejected(rejected: RejectedSentence, stop: RejectionStop): void {
      if (silenced || rejected.turn !== turn || stop.boundary === 'interrupted' || !isFinding(rejected.reason)) return;
      if (rejected.phase === 'repair' || repairsThisTurn >= 1) handOver(rejected);
      else pending = { ...rejected, audible: stop.audible };
    },
    /** Volat, kdykoli odpověď skončila nebo se zastavila: smaže zamítnuté položky a vyžádá čekající opravu. */
    settle(): void {
      if (!idle()) return;
      for (const itemId of pendingDeletes) {
        pendingDeletes.delete(itemId);
        send({ type: 'conversation.item.delete', item_id: itemId });
        log('rejected_history_item_deleted', { item: itemId });
      }
      const repair = pending;
      if (repair === null || repair.turn !== turn || silenced) return;
      pending = null;
      repairsThisTurn++;
      const full = `${instructions()}\n\n## Oprava předchozí odpovědi\n${repairInstruction(repair)}`;
      tagNextResponse?.('repair', full);
      send({ type: 'response.create', response: { instructions: full } });
      log('correction_requested', { source_response: repair.responseId, audible: repair.audible, reason: repair.reason });
    },
    bargeIn(): void {
      turn++;
      pending = null;
      repairsThisTurn = 0;
    },
    close(): void {
      turn++;
      pending = null;
      pendingDeletes.clear();
    },
  };
}
