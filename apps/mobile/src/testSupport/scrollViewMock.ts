import { createElement, useImperativeHandle, type ReactNode, type Ref } from 'react';

/** `ScrollView` jako hostitelský prvek `ScrollView`; nativní `scrollToEnd` posun jen zapíše (`nativeSystem.scrollsToEnd`). */
export const scrollViewMock = (record: { scrollsToEnd: number }) =>
  function ScrollView({ ref, ...props }: { ref?: Ref<unknown>; children?: ReactNode }) {
    useImperativeHandle(ref, () => ({ scrollToEnd: () => void record.scrollsToEnd++ }));

    return createElement('ScrollView', props);
  };
