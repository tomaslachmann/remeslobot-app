import { AskBar } from '@/ui/bar/AskBar';

const noop = () => undefined;

/**
 * Lišta hledání dole na obrazovkách šuplíku (návrh 10a, 10b, 11). Zatím je v klidu a nic nepřijme.
 * TODO(#849): hledání přes Báru.
 */
export function DrawerSearchBar() {
  return <AskBar kind="search" text="" disabled onChangeText={noop} onSend={noop} onMicrophonePress={noop} onCancelRecording={noop} onLockRecording={noop} />;
}
