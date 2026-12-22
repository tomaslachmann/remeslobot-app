import { useEffect, useRef, useState } from 'react';
import { Keyboard, StyleSheet, type FlatList, type LayoutChangeEvent, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';

/** Jak blízko horního okraje se starší zprávy začnou dočítat, a kdy je historie „dole“. */
const EDGE = 80;

/** Po ťuknutí tak dlouho je růst obsahu jeho následek (rozbalení dne v bloku kalendáře, #606), ne nová zpráva. */
const TAP_GRACE_MS = 700;

/**
 * Seznam historie, který po otevření stojí dole u nejnovější zprávy (17a). Dokud tam nesjede,
 * je skrytý očím i čtečce, takže nikdo neuvidí nejdřív nejstarší zprávy a skok ke konci.
 * Posun ke konci je nativní podle skutečné výšky obsahu (`FlatList.scrollToEnd` počítá z odhadu
 * výšek bublin, které při prvním rozvržení ještě nezná, a zůstane nahoře). Krátká historie,
 * která se vejde na obrazovku, je vidět hned. Posun nahoře před usazením (první rozvržení hlásí
 * posun 0) starší nedočítá; potom horní okraj zavolá `onReachTop`. Čtenáře, který odjel od
 * konce, nová výška obsahu (dočtené starší) dolů nestrhne.
 *
 * Seznam, do kterého se píše (`writing`, místnost; rozhovor s Bárou ho dostane bez `followsKeyboard`), navíc po vlastním odeslání sjede dolů vždy, ať
 * je zpráva i „Vrátit“ vidět, a drží nejnovější zprávu, když výřez zmenší klávesnice. Na iOS se
 * výřez zmenšuje animací a posun při `onLayout` počítá se starou výškou (krátký seznam tak zůstal
 * nahoře), proto se posun zopakuje, až klávesnice dojede; na Androidu `keyboardDidShow` přijde
 * dřív než zmenšení výřezu a posun udělá `onLayout`.
 */
export function useStartAtNewest<Item>(onReachTop: () => void, writing?: { readonly sent: number; readonly followsKeyboard?: boolean }) {
  const list = useRef<FlatList<Item>>(null);
  const [settled, setSettled] = useState(false);
  const following = useRef(true);
  const touchedAt = useRef(0);
  const size = useRef({ viewport: 0, content: 0 });
  const settle = () => setSettled(true);
  const shrankForKeyboard = useRef(false);
  const scrollToNewest = () => list.current?.getNativeScrollRef()?.scrollToEnd({ animated: false });
  const sent = writing?.sent ?? 0;
  const followsKeyboard = writing !== undefined && writing.followsKeyboard !== false;
  useEffect(() => {
    if (sent === 0) return;
    following.current = true;
    // Odeslání z karty v bloku (Shrň mi den) je ťuknutí; jeho následek, odpověď dole, ale seznam ke konci strhnout má.
    touchedAt.current = 0;
    scrollToNewest();
  }, [sent]);
  useEffect(() => {
    if (!followsKeyboard) return undefined;
    const shown = Keyboard.addListener('keyboardDidShow', () => {
      // Rozhoduje stav při zmenšení: `following` mezitím shodí `onScroll` z animace bez gesta.
      if (shrankForKeyboard.current) {
        following.current = true;
        scrollToNewest();
      }
      shrankForKeyboard.current = false;
    });
    // Na Androidu zmenšení přijde až po `keyboardDidShow`: příznak nesmí přežít do dalšího otevření.
    const hidden = Keyboard.addListener('keyboardDidHide', () => {
      shrankForKeyboard.current = false;
    });

    return () => {
      shown.remove();
      hidden.remove();
    };
  }, [followsKeyboard]);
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
      const shrank = nativeEvent.layout.height < size.current.viewport;
      size.current.viewport = nativeEvent.layout.height;
      settleWhenFits();
      if (followsKeyboard && shrank && following.current) {
        shrankForKeyboard.current = true;
        scrollToNewest();
      }
    },
    // Kdo seznam táhne prstem, ten si pozici určil sám a dojetí klávesnice ho nestrhne.
    onScrollBeginDrag: () => {
      shrankForKeyboard.current = false;
    },
    onContentSizeChange: (_width: number, height: number) => {
      size.current.content = height;
      settleWhenFits();
      // Obsah, který vyrostl hned po ťuknutí (rozbalení v bloku), čtenáře nestrhne ke konci: ťuknutý řádek zůstane, kde je.
      if (following.current && Date.now() - touchedAt.current < TAP_GRACE_MS) following.current = false;
      else if (following.current) scrollToNewest();
    },
    onTouchStart: () => {
      touchedAt.current = Date.now();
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
