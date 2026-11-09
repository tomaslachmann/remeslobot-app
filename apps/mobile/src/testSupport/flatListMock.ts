import { createElement, Fragment, useImperativeHandle, useRef, type ReactElement, type Ref } from 'react';

/** Kam napodobený seznam zapisuje posuny (`nativeSystem`). */
type ListRecord = {
  scrollsToEnd: number;
  scrollsToIndex: { index: number; viewPosition?: number; viewOffset?: number }[];
  scrollsToOffset: { offset: number }[];
};

type FlatListProps = {
  data: readonly unknown[];
  renderItem: (info: { item: unknown; index: number }) => ReactElement | null;
  keyExtractor: (item: unknown, index: number) => string;
  ListHeaderComponent?: ReactElement | null;
  onScroll?: (event: ReturnType<typeof scrollEventAt>) => void;
  onContentSizeChange?: (width: number, height: number) => void;
  ref?: Ref<unknown>;
  [prop: string]: unknown;
};

/** Napodobený seznam: výřez 600 bodů, obsah výchozí 4000 bodů (vyšší než obrazovka). */
export const listGeometry = { width: 390, content: 4000, viewport: 600 };

/** Událost posunu seznamu na `y` od horního okraje obsahu výšky `content`. */
export const scrollEventAt = (y: number, content = listGeometry.content) => ({
  nativeEvent: {
    contentOffset: { x: 0, y },
    contentSize: { width: listGeometry.width, height: content },
    layoutMeasurement: { width: listGeometry.width, height: listGeometry.viewport },
  },
});

/**
 * `FlatList` jako hostitelský prvek `FlatList` se záhlavím a všemi položkami (test čte jeho
 * `onScroll`, `onLayout` a `onContentSizeChange`). Nativní `scrollToEnd` posun zapíše a jako
 * skutečný seznam ho ohlásí událostí posunu dole; obsah, který se vejde do výřezu, se neposune.
 */
export const flatListMock = (record: ListRecord) =>
  function FlatList({ data, renderItem, keyExtractor, ListHeaderComponent = null, ref, ...props }: FlatListProps) {
    const items = data.map((item, index) => createElement(Fragment, { key: keyExtractor(item, index) }, renderItem({ item, index })));
    const content = useRef(0);
    const onContentSizeChange = (width: number, height: number) => {
      content.current = height;
      props.onContentSizeChange?.(width, height);
    };
    useImperativeHandle(ref, () => ({
      getNativeScrollRef: () => ({
        scrollToEnd: () => {
          record.scrollsToEnd++;
          if (content.current > listGeometry.viewport) props.onScroll?.(scrollEventAt(content.current - listGeometry.viewport, content.current));
        },
      }),
      scrollToIndex: ({ index, viewPosition, viewOffset }: { index: number; viewPosition: number; viewOffset: number }) => record.scrollsToIndex.push({ index, viewPosition, viewOffset }),
      scrollToOffset: ({ offset }: { offset: number }) => record.scrollsToOffset.push({ offset }),
    }));

    return createElement('FlatList', { ...props, onContentSizeChange }, ListHeaderComponent, ...items);
  };
