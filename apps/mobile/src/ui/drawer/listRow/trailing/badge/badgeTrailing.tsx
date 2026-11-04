import { Badge } from '../../../../status/badge/Badge';
import { badgeKinds, type BadgeKindName } from '../../../../status/badge/badgeKinds';
import type { TrailingKind } from '../trailingKind';

/** Stav slovem vpravo („Dluží“, „Zaplaceno“); odznak z registru odznaků. */
export const badgeTrailing: TrailingKind<{ readonly badge: BadgeKindName }> = {
  render: ({ badge }) => <Badge kind={badge} />,
  spoken: ({ badge }) => badgeKinds[badge].label,
};
