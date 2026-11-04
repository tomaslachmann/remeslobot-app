import type { ReactNode } from 'react';

/** Druh obsahu vpravo v řádku: co ukáže a co z toho přečte čtečka (`null` = nic, jen ozdoba). */
export type TrailingKind<Input> = {
  readonly render: (input: Input) => ReactNode;
  readonly spoken: (input: Input) => string | null;
};
