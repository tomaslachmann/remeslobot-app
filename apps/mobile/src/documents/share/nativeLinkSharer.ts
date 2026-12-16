import { Share } from 'react-native';
import type { LinkSharer } from './LinkSharer';

/**
 * Odkaz přes `Share` z React Native 0.88 (nová závislost není potřeba). Odkaz je jako `message`, protože
 * ten čte iOS i Android; `url` by na Androidu systém zahodil. Zavření nabídky bez volby není chyba.
 */
export const nativeLinkSharer: LinkSharer = {
  async share(url) {
    await Share.share({ message: url });
  },
};
