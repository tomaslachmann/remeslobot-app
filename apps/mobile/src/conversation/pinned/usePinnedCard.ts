import { useCallback, useEffect, useRef, useState, type RefObject } from 'react';
import { AccessibilityInfo, AppState, type FlatList } from 'react-native';
import type { ProposalCards } from '@/conversation/proposals/useProposals';
import { waitingCards, type CardAnchor, type ConversationRow } from '@/conversation/rows/conversationRows';
import { minimumTouchTarget, spacing } from '@/ui/theme';
import { useScrollToRow } from './useScrollToRow';

/**
 * Jak dlouho se viditelné řádky nesmí změnit, aby se jim věřilo. Seznam po otevření dojíždí dolů po
 * kouskech a nová karta dorazí dřív, než ji seznam změří: co je na obrazovce jen na okamžik, se
 * nepočítá, a karta, která přijela, se ani na okamžik nepřipne.
 */
export const LIST_QUIET_MS = 300;

/** Kolik místa nahoře v seznamu zabere připnutí: co je pod ním, musí jít odkrýt. */
export const PIN_CLEARANCE = minimumTouchTarget + spacing.l;

type Options = {
  readonly rows: readonly ConversationRow[];
  readonly stateOf: ProposalCards['stateOf'];
  readonly list: RefObject<FlatList<ConversationRow> | null>;
  /** Seznam dojel k nejnovějšímu; do té doby je skrytý a to, co hlásí, nikdo nevidí. */
  readonly settled: boolean;
  /** Rozhovor není překrytý místností. */
  readonly focused: boolean;
};

const sameKeys = (a: readonly string[], b: readonly string[]) => a.length === b.length && a.every((key, index) => key === b[index]);

/**
 * Připnutí nevyřízené karty mimo obrazovku (#650). Karta je připnutá, dokud ji řemeslník neuvidí:
 * dokud nepřijela na obrazovku; vyřídit ji nemusí. Co jednou viděl, se znovu nepřipne, ani když odjede.
 * Paměť je jen po dobu otevřeného rozhovoru. Druh karty nerozhoduje (`waitingCards`). Připnutá je
 * první čekající v pořadí na obrazovce, další přijde na řadu, až tuhle uvidí. Viděné se počítá jen
 * nad skutečně viditelným seznamem: ne před dojetím, ne pod místností a ne v pozadí; po návratu
 * se dopočítá, seznam se bez změny řádků sám neozve.
 */
export function usePinnedCard({ rows, stateOf, list, settled, focused }: Options) {
  const waiting = waitingCards(rows, stateOf);
  const waitingKeys = waiting.map(({ key }) => key).join(' ');
  const [pinned, setPinned] = useState<readonly string[]>([]);
  const inView = useRef(false);
  const candidates = useRef<readonly string[]>([]);
  const visible = useRef<readonly string[]>([]);
  const seen = useRef(new Set<string>());
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  // Kam čtečka přejde, až karta přijede; ťuknutí ji samo nepřesune, jen posune seznam.
  const focusTarget = useRef<string | null>(null);
  const anchors = useRef(new Map<string, CardAnchor>());
  const { scrollToRow, onScrollToIndexFailed } = useScrollToRow(list, PIN_CLEARANCE);

  const check = useCallback(() => {
    if (!inView.current || AppState.currentState !== 'active') return;
    visible.current.forEach((key) => seen.current.add(key));
    const next = candidates.current.filter((key) => !seen.current.has(key));
    setPinned((current) => (sameKeys(current, next) ? current : next));
    const target = focusTarget.current;
    if (target === null || !seen.current.has(target)) return;
    focusTarget.current = null;
    const anchor = anchors.current.get(target);
    if (anchor) AccessibilityInfo.sendAccessibilityEvent(anchor, 'focus');
  }, []);

  const schedule = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
    timer.current = setTimeout(check, LIST_QUIET_MS);
  }, [check]);

  useEffect(() => {
    candidates.current = waitingKeys === '' ? [] : waitingKeys.split(' ');
    inView.current = settled && focused;
    schedule();
  }, [focused, schedule, settled, waitingKeys]);

  useEffect(() => {
    const subscription = AppState.addEventListener('change', schedule);

    return () => {
      subscription.remove();
      if (timer.current !== null) clearTimeout(timer.current);
    };
  }, [schedule]);

  const onViewableItemsChanged = useCallback(
    ({ viewableItems }: { viewableItems: readonly { item: { key: string } }[] }) => {
      visible.current = viewableItems.map(({ item }) => item.key);
      schedule();
    },
    [schedule],
  );

  const anchorCard = useCallback(
    (key: string) => (node: CardAnchor | null) => {
      if (node) anchors.current.set(key, node);
      else anchors.current.delete(key);
    },
    [],
  );

  const shown = waiting.filter(({ key }) => pinned.includes(key));
  const card = shown[0] ?? null;

  return {
    /** Připnutá karta; `null`, když žádná nevyřízená není mimo obrazovku. */
    card,
    /** Kolik karet na řemeslníka čeká mimo obrazovku, i s tou připnutou. */
    waitingCount: shown.length,
    /** Sjede k připnuté kartě; hledá ji podle klíče, starší den řádky posune. */
    goToCard: () => {
      if (card === null) return;
      focusTarget.current = card.key;
      scrollToRow(rows.findIndex(({ key }) => key === card.key));
    },
    onViewableItemsChanged,
    onScrollToIndexFailed,
    /** Odkaz na kartu v seznamu, ať na ni může přejít čtečka. */
    anchorCard,
  };
}
