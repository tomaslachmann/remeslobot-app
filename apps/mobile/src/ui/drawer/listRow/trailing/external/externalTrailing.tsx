import { Icon } from '@/ui/icon/Icon';
import { colors, drawerSizes } from '@/ui/theme';
import type { TrailingKind } from '@/ui/drawer/listRow/trailing/trailingKind';

/** Šipka ven: řádek otevře jinou aplikaci (mapu), ne detail. Je to ozdoba; co ťuknutí udělá, řekne čtečce nápověda řádku. */
export const externalTrailing: TrailingKind<object> = {
  render: () => <Icon name="openOutside" size={drawerSizes.chevronSize} tint={colors.text.gray} />,
  spoken: () => null,
};
