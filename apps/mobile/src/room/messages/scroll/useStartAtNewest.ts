import { useEffect, useRef, useState } from 'react';
import { StyleSheet, type FlatList, type LayoutChangeEvent, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';

/** Jak blízko horního okraje se starší zprávy začnou dočítat, a kdy je historie „dole“. */
const EDGE = 80;

/**
 * Seznam historie, který po otevření stojí dole u nejnovější zprávy (17a). Dokud tam nesjede,
 * je skrytý očím i čtečce, takže nikdo neuvidí nejdřív nejstarší zprávy a skok ke konci.
 * Posun ke konci je nativní podle skutečné výšky obsahu (`FlatList.scrollToEnd` počítá z odhadu
 * výšek bublin, které při prvním rozvržení ještě nezná, a zůstane nahoře). Krátká historie,
 * která se vejde na obrazovku, je vidět hned. Posun nahoře před usazením (první rozvržení hlásí
 * posun 0) starší nedočítá; potom horní okraj zavolá `onReachTop`. Čtenáře, který odjel od
 * konce, nová výška obsahu (dočtené starší) dolů nestrhne. Po vlastním odeslání (`sent`) seznam
 * sjede dolů vždy, ať je zpráva i „Vrátit“ vidět; výška s novou zprávou může přijít až potom.
 */
export function useStartAtNewest<Item>(onReachTop: () => void, sent = 0) {
  const list = useRef<FlatList<Item>>(null);
  const [settled, setSettled] = useState(false);
  const following = useRef(true);
  const size = useRef({ viewport: 0, content: 0 });
  const settle = () => setSettled(true);
  useEffect(() => {
    if (sent === 0) return;
    following.current = true;
    list.current?.getNativeScrollRef()?.scrollToEnd({ animated: false });
  }, [sent]);
  const settleWhenFits = () => {
    const { viewport, content } = size.current;
    if (viewport > 0 && content > 0 && content - viewport < EDGE) settle();
  };

  return {
    ref: list,
    style: settled ? undefined : styles.hidden,
    accessibilityElementsHidden: !settled,
    importantForAccessibility: settled ? ('auto' as const) : ('no-hide-descendants' as const),
    onLayout: ({ nativeEvent }: LayoutChangeEvent) => {
      // Otevřená klávesnice výřez zmenší: kdo stál dole, zůstane u nejnovější zprávy.
      const shrank = nativeEvent.layout.height < size.current.viewport;
      size.current.viewport = nativeEvent.layout.height;
      settleWhenFits();
      if (shrank && following.current) list.current?.getNativeScrollRef()?.scrollToEnd({ animated: false });
    },
    onContentSizeChange: (_width: number, height: number) => {
      size.current.content = height;
      settleWhenFits();
      if (following.current) list.current?.getNativeScrollRef()?.scrollToEnd({ animated: false });
    },
    onScroll: ({ nativeEvent }: NativeSyntheticEvent<NativeScrollEvent>) => {
      const { contentOffset, contentSize, layoutMeasurement } = nativeEvent;
      const atBottom = contentSize.height - layoutMeasurement.height - contentOffset.y < EDGE;
      if (atBottom) settle();
      following.current = atBottom || !settled;
      if (settled && contentOffset.y < EDGE) onReachTop();
    },
  };
}

const styles = StyleSheet.create({ hidden: { opacity: 0 } });
