import { useState, type ReactNode } from 'react';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { useIdempotentWrite } from '@/api/idempotency/useIdempotentWrite';
import type { Rejected } from '@/api/rejection';
import { Button } from '@/ui/controls/button/Button';
import { CodeInput } from '@/ui/controls/codeInput/CodeInput';
import { Screen } from '@/ui/screen/Screen';
import { formatSeconds, useCountdown } from '@/ui/useCountdown';

/** Odeslaný kód (SMS i e-mail): za kolik sekund jde poslat znovu a kolik má číslic (délku zná jen server, #438). */
export type SentCode = { resendAfter: number; codeLength: number };

type Texts = { title: string; subtitle: string; inputLabel: string };

type ViewProps = Texts & {
  code: string;
  codeLength: number;
  error: string | null;
  submitting: boolean;
  resending: boolean;
  /** Za kolik sekund jde poslat znovu; 0 = hned. */
  remaining: number;
  onChange: (code: string) => void;
  onSubmit: () => void;
  onResend: () => void;
  /** Další akce pod „Poslat znovu“. */
  extraAction?: ReactNode;
};

/** Vzhled kroku s kódem bez serveru (používá ho i Storybook). */
export function CodeStepView({ title, subtitle, inputLabel, code, codeLength, error, submitting, resending, remaining, onChange, onSubmit, onResend, extraAction }: ViewProps) {
  return (
    <Screen
      title={title}
      subtitle={subtitle}
      error={error}
      actions={
        <>
          <Button label="Pokračovat" onPress={onSubmit} disabled={code.trim() === ''} busy={submitting} />
          <Button
            label={remaining > 0 ? `Poslat znovu za ${formatSeconds(remaining)}` : 'Poslat znovu'}
            variant="secondary"
            onPress={onResend}
            disabled={remaining > 0}
            busy={resending}
          />
          {extraAction}
        </>
      }
    >
      <CodeInput label={inputLabel} value={code} onChange={onChange} length={codeLength} autoFocus />
    </Screen>
  );
}

/** Odpověď na nové poslání kódu: nový kód, nebo odmítnutí (i adresy samé). */
export type ResendOutcome = ({ status: 'sent' } & SentCode) | Rejected;

type Props = Texts & {
  sent: SentCode;
  /** Ověří opsaný kód. Vrácené odmítnutí se ukáže na obrazovce; `undefined` = už se pokračuje dál. */
  submit: (key: RequestKey, code: string) => Promise<Rejected | undefined>;
  resend: (key: RequestKey) => Promise<ResendOutcome>;
  extraAction?: ReactNode;
};

/**
 * Krok s kódem, společný pro kód z SMS i z e-mailu (#210): pole po číslicích, „Pokračovat“, „Poslat znovu“
 * s odpočtem a chyba ze serveru (špatný nebo prošlý kód, zámek, výpadek sítě). Počet políček je počet číslic
 * z odpovědi serveru na odeslání kódu (#438).
 */
export function CodeStep({ sent, submit, resend, ...texts }: Props) {
  const [code, setCode] = useState('');
  const [codeLength, setCodeLength] = useState(sent.codeLength);
  const [error, setError] = useState<string | null>(null);
  const { remaining, restart } = useCountdown(sent.resendAfter);
  const submitting = useIdempotentWrite(submit);
  const resending = useIdempotentWrite(resend);

  const confirm = async () => {
    setError(null);
    const outcome = await submitting.run(code.trim());
    if (outcome !== undefined) setError(outcome.rejection.message);
  };

  const sendAgain = async () => {
    setError(null);
    const outcome = await resending.run();
    // Adresu server přijal už při prvním kódu; kdyby ji teď odmítl, je to chyba obrazovky.
    if (outcome.status !== 'sent') return setError(outcome.rejection.message);
    setCodeLength(outcome.codeLength);
    restart(outcome.resendAfter);
  };

  return (
    <CodeStepView
      {...texts}
      code={code}
      codeLength={codeLength}
      error={error}
      submitting={submitting.busy}
      resending={resending.busy}
      remaining={remaining}
      onChange={(value) => {
        setCode(value);
        submitting.reset();
      }}
      onSubmit={() => void confirm()}
      onResend={() => void sendAgain()}
    />
  );
}
