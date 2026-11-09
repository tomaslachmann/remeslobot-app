import type { ConversationDay } from '@/conversation/conversationSource';
import type { ConversationRow, RowBase } from '@/conversation/rows/conversationRows';
import type { ThoughtWord } from '@/ui/conversation/thinking/thoughtWords';
import { motion } from '@/ui/theme';
import type { CollapsedThought, ThinkingState } from './thinkingRound';

/** Koule, popisek a řádek textu, dokud Bára přemýšlí. Jediný: klíč drží kouli v chodu po celé kolo. */
export type ThinkingStageRow = RowBase & { readonly view: 'thinkingStage'; readonly thought: string; readonly words: readonly ThoughtWord[] };

/** Sbalené „Přemýšlela X s“ nad odpovědí. `fresh`: doběhlo právě teď, řádek se ukáže plynule. */
export type ThinkingTraceRow = RowBase & { readonly view: 'thinkingTrace'; readonly thought: CollapsedThought; readonly fresh: boolean };

/** Řádek přemýšlení nemá vlastní záznam ani nic, co by Bára četla nahlas. */
const silentRow = { author: 'assistant', text: '', arriving: false, complete: true, final: true } as const;

const STAGE_KEY = 'thinking-stage';

/** Bára právě přemýšlí a je to vidět. */
export const showsThinking = (rows: readonly ConversationRow[]) => rows.some((row) => row.view === 'thinkingStage');

const storedThoughts = (pages: readonly ConversationDay[]) =>
  new Map(
    pages.flatMap((day) =>
      day.entries.flatMap(({ turn_id: turnId, thinking }) =>
        turnId !== null && thinking !== null && thinking.duration_ms >= motion.thinking.appearAfter
          ? ([[turnId, { text: thinking.text, durationMs: thinking.duration_ms }]] as const)
          : [],
      ),
    ),
  );

/**
 * Doplní do řádků přemýšlení. Sbalený řádek stojí nad první věcí svého tahu; tah, který nic nemá,
 * ho nemá nad čím ukázat. Uložený záznam má přednost před tím, co doběhlo živě, a nese stejný klíč:
 * přechod je tentýž řádek. Dokud kolo běží, jeho věta se neukazuje: Bára nejdřív domyslí, pak mluví
 * (35d). Co není v řádcích, neřekne ani čtečka a karta tahu počká s ním (`cardReveal`).
 */
export function placeThinking(rows: readonly ConversationRow[], pages: readonly ConversationDay[], { round, finished }: ThinkingState): readonly ConversationRow[] {
  const thoughts = new Map<string, CollapsedThought>([...finished, ...storedThoughts(pages)]);
  const playing = round?.turnId ?? null;
  const placed = new Set<string>();
  const shown = rows
    .filter((row) => playing === null || row.view !== 'assistant' || row.turnId !== playing)
    .flatMap((row): ConversationRow[] => {
      const { turnId } = row;
      const thought = turnId === null ? undefined : thoughts.get(turnId);
      if (turnId === null || thought === undefined || turnId === playing || placed.has(turnId)) return [row];
      placed.add(turnId);

      return [{ ...silentRow, key: `thinking-${turnId}`, view: 'thinkingTrace', turnId, thought, fresh: finished.has(turnId) }, row];
    });
  if (round === null || !round.appeared) return shown;
  const stage: ThinkingStageRow = { ...silentRow, key: STAGE_KEY, view: 'thinkingStage', turnId: round.turnId, thought: round.text, words: round.words };
  const firstOfTurn = playing === null ? -1 : shown.findIndex((row) => row.turnId === playing);

  return firstOfTurn === -1 ? [...shown, stage] : [...shown.slice(0, firstOfTurn), stage, ...shown.slice(firstOfTurn)];
}
