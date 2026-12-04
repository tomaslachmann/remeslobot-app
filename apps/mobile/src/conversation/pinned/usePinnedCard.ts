import { useCallback, useEffect, useRef, useState, type RefObject } from 'react';
import { AccessibilityInfo, type FlatList, type LayoutChangeEvent } from 'react-native';
import { conversationTexts } from '@/conversation/conversationTexts';
import type { CardAnchor } from '@/conversation/proposals/conversationProposals';
import type { ProposalCards } from '@/conversation/proposals/useProposals';
import { waitingCards, type ConversationRow } from '@/conversation/rows/conversationRows';
import { useDeferredOnScreen } from '@/conversation/seen/useDeferredOnScreen';
import { announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import { spacing } from '@/ui/theme';
import { useScrollToRow } from './useScrollToRow';

/**
 * Jak dlouho se viditelné řádky nesmí změnit, aby se jim věřilo. Seznam po otevření dojíždí dolů po
 * kouskech a nová karta dorazí dřív, než ji seznam změří: co je na obrazovce jen na okamžik, se
 * nepočítá, a karta, která přijela, se ani na okamžik nepřipne.
 */
export const LIST_QUIET_MS = 300;

/** Odsazení připnutí od horního okraje seznamu. */
export const PIN_INSET = spacing.s;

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
 * první neviděná v pořadí na obrazovce, další přijde na řadu, až tuhle uvidí. Viděné se počítá jen
 * nad skutečně viditelným seznamem: ne před dojetím, ne pod místností a ne v pozadí. Čtečka připnutí
 * ohlásí jednou, když se v otevřeném rozhovoru poprvé objeví; karta, která se hlásí sama, ne.
 */
export function usePinnedCard({ rows, stateOf, list, settled, focused }: Options) {
  const waiting = waitingCards(rows, stateOf);
  const waitingKeys = waiting.map(({ key }) => key).join(' ');
  const [pinned, setPinned] = useState<readonly string[]>([]);
  const [pinHeight, setPinHeight] = useState(0);
  // Připnutí roste s písmem: nad kartou i nad začátkem seznamu musí být místa, kolik opravdu zabírá.
  const clearance = pinHeight + 2 * PIN_INSET;
  const candidates = useRef<readonly string[]>([]);
  const seen = useRef(new Set<string>());
  const anchors = useRef(new Map<string, CardAnchor>());
  const announced = useRef(false);
  const { scrollToRow, retry, stop, scrollTarget, onScrollToIndexFailed } = useScrollToRow(list, rows, clearance);

  const check = useCallback(
    (visible: readonly string[]) => {
      visible.forEach((key) => seen.current.add(key));
      const next = candidates.current.filter((key) => !seen.current.has(key));
      setPinned((current) => (sameKeys(current, next) ? current : next));
      const target = scrollTarget();
      if (target === null) return;
      // Cíl posunu je na místě, až je vidět teď: karta, ke které vede odkaz (#1726), mohla být vidět dřív a odjet.
      if (!visible.includes(target)) {
        retry();

        return;
      }
      stop();
      // Ťuknutí posune jen seznam, čtečka zůstane stát na připnutí, které právě zmizelo.
      const anchor = anchors.current.get(target);
      if (anchor) AccessibilityInfo.sendAccessibilityEvent(anchor, 'focus');
    },
    [retry, scrollTarget, stop],
  );

  const plan = useCallback((visible: readonly string[]) => () => check(visible), [check]);
  const { setVisible, reschedule } = useDeferredOnScreen(plan, LIST_QUIET_MS, settled && focused);

  useEffect(() => {
    candidates.current = waitingKeys === '' ? [] : waitingKeys.split(' ');
    reschedule();
  }, [reschedule, waitingKeys]);

  const onViewableItemsChanged = useCallback(
    ({ viewableItems }: { viewableItems: readonly { item: { key: string } }[] }) => setVisible(viewableItems.map(({ item }) => item.key)),
    [setVisible],
  );

  const anchorCard = useCallback(
    (key: string) => (node: CardAnchor | null) => {
      if (node) anchors.current.set(key, node);
      else anchors.current.delete(key);
    },
    [],
  );

  const card = waiting.find(({ key }) => pinned.includes(key)) ?? null;
  const message = card && (waiting.length > 1 ? `${card.arrival} ${conversationTexts.pinnedCard.more(waiting.length)}` : card.arrival);

  useEffect(() => {
    if (card === null || card.fresh || message === null || announced.current) return;
    announced.current = true;
    announceAfterSpeech(message);
  }, [card, message]);

  return {
    /** Připnutá karta; `null`, když žádná neviděná není mimo obrazovku. */
    card,
    /** Co připnutí říká. */
    message,
    /** Kolik místa nahoře v seznamu připnutí zabírá. */
    clearance,
    onPinLayout: useCallback(({ nativeEvent }: LayoutChangeEvent) => setPinHeight(nativeEvent.layout.height), []),
    /** Sjede k připnuté kartě. */
    goToCard: () => {
      if (card === null) return;
      scrollToRow(card.key);
      reschedule();
    },
    /** Sjede k řádku podle klíče, třeba ke kartě, na kterou odkazuje jiná karta (#1726). */
    goToRow: (key: string) => {
      scrollToRow(key);
      reschedule();
    },
    /** Řemeslník si seznam posouvá sám: opakování posunu mu ho nesmí vzít. */
    stopGoingToCard: stop,
    onViewableItemsChanged,
    onScrollToIndexFailed,
    /** Odkaz na první prvek karty, který čtečka přečte. */
    anchorCard,
  };
}
