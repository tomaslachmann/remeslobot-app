import { Icon } from '@/ui/icon/Icon';
import { colors, drawerSizes } from '@/ui/theme';
import type { TrailingKind } from '@/ui/drawer/listRow/trailing/trailingKind';

/** Šipka vpravo: řádek vede dál. Je to ozdoba, čtečce stačí role tlačítka. */
export const chevronTrailing: TrailingKind<object> = {
  render: () => <Icon name="chevron" size={drawerSizes.chevronSize} tint={colors.text.gray} />,
  spoken: () => null,
};
