import { Modal } from 'react-native';
import { SheetSurface, type SheetSurfaceProps } from './SheetSurface';

type Props = SheetSurfaceProps & {
  /** Je list otevřený; zavřený list nic nekreslí. */
  visible: boolean;
};

/**
 * Spodní list nad obrazovkou, která ho sama otevírá (nabídka kanálů): vlastní `Modal` a v něm
 * povrch listu. Zavře ho i systémové Zpět. Obrazovka, která je sama modální trasou navigace,
 * kreslí jen `SheetSurface`.
 */
export function BottomSheet({ visible, title, onClose, children }: Props) {
  if (!visible) return null;

  return (
    <Modal transparent visible animationType="none" statusBarTranslucent navigationBarTranslucent onRequestClose={onClose}>
      <SheetSurface title={title} onClose={onClose}>
        {children}
      </SheetSurface>
    </Modal>
  );
}
