import { Badge } from '@/ui/status/badge/Badge';
import { badgeKinds, type BadgeKindName } from '@/ui/status/badge/badgeKinds';
import type { TrailingKind } from '@/ui/drawer/listRow/trailing/trailingKind';

/** Stav slovem vpravo („Dluží“, „Zaplaceno“); odznak z registru odznaků. */
export const badgeTrailing: TrailingKind<{ readonly badge: BadgeKindName }> = {
  render: ({ badge }) => <Badge kind={badge} />,
  spoken: ({ badge }) => badgeKinds[badge].label,
};
