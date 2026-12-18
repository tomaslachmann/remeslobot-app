import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useSignOut } from '@/session/useSignOut';
import { Button } from '@/ui/controls/button/Button';
import type { ButtonVariantName } from '@/ui/controls/button/buttonVariants';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { accountTexts as texts } from '../accountTexts';

/**
 * Odhlášení tohoto telefonu (#315, UC-6): odkaz „Odhlásit se“ (návrh 22a) otevře list s potvrzením
 * a teprve „Odhlásit“ pošle `DELETE /auth/token` (`useSignOut`). Po úspěchu stav přihlášení přepne
 * na přihlašovací obrazovku sám. Bez spojení nebo při chybě serveru zůstane uživatel přihlášený a list
 * řekne proč; nic se neodkládá ani neopakuje samo (ADR 0043). Během odhlašování list nejde zavřít.
 *
 * `variant`: vzhled odkazu, který list otevře; v Účtu odkaz (návrh 22a), bez firmy jediná akce obrazovky.
 */
export function SignOutAction({ variant = 'link' }: { variant?: ButtonVariantName }) {
  const { signOut, busy, error } = useSignOut();
  const [open, setOpen] = useState(false);
  const close = () => {
    if (!busy) setOpen(false);
  };

  return (
    <>
      <Button label={texts.signOut} variant={variant} onPress={() => setOpen(true)} />
      <BottomSheet visible={open} title={texts.signOutTitle} onClose={close}>
        <View style={styles.body}>
          {error === null ? null : <InfoStrip kind="warning" message={error} />}
          <Text style={styles.lead}>{texts.signOutLead}</Text>
          <View style={styles.actions}>
            <Button label={texts.signOutConfirm} busy={busy} onPress={() => void signOut()} />
            <Button label={texts.signOutCancel} variant="secondary" disabled={busy} onPress={close} />
          </View>
        </View>
      </BottomSheet>
    </>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  lead: { ...typography.callout, color: colors.text.ink },
  actions: { gap: spacing.s },
});
