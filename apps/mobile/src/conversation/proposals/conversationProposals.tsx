import { useMemo, type ComponentRef, type ReactNode, type Ref } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import { Button } from '@/ui/controls/button/Button';
import { AssistantSentence } from '@/ui/conversation/assistantSentence/AssistantSentence';
import { SuggestedReplies } from '@/ui/conversation/suggestedReply/SuggestedReplies';
import { Widget } from '@/ui/conversation/widget/Widget';
import { defaultAssistant, useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { contactRouteOf } from '@/links/external/contactRoutes';
import { openExternal } from '@/links/external/openExternal';
import { ContactRefusedNotice } from '@/people/contactRefusal/ContactRefusedNotice';
import { mapHint, openMap } from '@/places/map/openMap';
import { roomTexts } from '@/room/roomTexts';
import type { ReaderGender } from '@/session/useReaderGender';
import { withEnquiry } from './enquiry/enquiryFace';
import { approvalProposal } from './kinds/approval/approvalProposal';
import { CardLinesContext, type CardLine } from './lines/cardLines';
import { noticeProposal } from './kinds/notice/noticeProposal';
import { questionProposal } from './kinds/question/questionProposal';
import type { OpenProposal, ProposalChoice, ProposalFace, ProposalModule, ProposalType } from './proposalModule';
import { proposalTexts } from './proposalTexts';
import { isComposed } from './agreements/agreementCard';
import { useAgreementCard, type PreviewAgreements } from './agreements/useAgreementCard';

/**
 * Registr návrhů v rozhovoru (#171): každý druh z kontraktu má modul. Typ vyžaduje modul pro každý
 * druh `OpenProposal`, takže nový druh v kontraktu bez modulu neprojde typovou kontrolou. Rozhovor
 * se podle druhu nevětví.
 */
export const conversationProposals: { readonly [Type in ProposalType]: ProposalModule<Type> } = {
  notice: noticeProposal,
  question: questionProposal,
  approval: approvalProposal,
};

/** Registr pod obecným klíčem: server může poslat druh, o kterém typy nevědí. */
type ProposalRegistry = Readonly<Record<string, (proposal: never, reader: ReaderGender, assistant: Assistant) => ProposalFace | null>>;

const cancelChoice: ProposalChoice = { label: proposalTexts.cancelOffer.confirm, send: (target, key) => target.confirmCancel(key) };

/** Co přidá stav návrhu: po lhůtě Bára nabídne zrušení (16e), odpovědět jde dál. */
const statusFaces = new Map<OpenProposal['status'], (face: ProposalFace) => ProposalFace>([
  [
    'cancel_offered',
    (face) => ({
      ...face,
      note: [face.note, proposalTexts.cancelOffer.note].filter(Boolean).join(' '),
      replies: [...face.replies, cancelChoice],
    }),
  ],
]);

/** Tlačítka na neověřené kontakty zákazníka (#804): ťuknutí otevře volání nebo mail, ozývá se řemeslník sám. */
function UnverifiedContacts({ contacts }: { readonly contacts: NonNullable<NonNullable<OpenProposal['customer']>['unverified_contacts']> }) {
  return contacts.flatMap(({ type, value }) => {
    const route = contactRouteOf(type);
    if (route === undefined) return [];
    const open = () => void openExternal(route.href(value));

    return [<Button key={`${type}:${value}`} variant="secondary" size="M" icon={route.icon} label={roomTexts.unverifiedContact(value)} onPress={open} />];
  });
}

/**
 * Kam by se jelo (#867): u návrhu s termínem místo zakázky toho termínu, jinak místa poptávek zákazníka;
 * každé se zakázkou, neověřenou adresu řemeslník pozná. Které zakázky to jsou, vybírá server (`job_sites`).
 * Ťuknutí na adresu otevře mapu (#886).
 */
function JobSites({ jobs }: { readonly jobs: NonNullable<OpenProposal['job_sites']> }) {
  return jobs.map(({ id, title, site }) => (
    <Button key={id} variant="secondary" size="M" icon="navigate" label={proposalTexts.jobSite(title, roomTexts.site(site))} accessibilityHint={mapHint} onPress={() => void openMap(site.address)} />
  ));
}

/** Za větu karty kteréhokoli druhu připojí, že se Bára ptá kvůli střetu dvou dohod (`asks_because`, #2537). */
function withCrossing(face: ProposalFace, proposal: OpenProposal): ProposalFace {
  const { asks_because: because } = proposal;

  // Karta, která se skládá na telefonu, má otázku na každý střet zvlášť (#2538).
  return because === undefined || isComposed(proposal) ? face : { ...face, sentence: [face.sentence, because].filter(Boolean).join(' ') };
}

/**
 * Jak návrh vypadá podle modulu svého druhu, v rodě toho, kdo čte (`reader`, bez něj jako dosud);
 * poptávku, kterou návrh nese, k tomu přidá {@link withEnquiry} a střet dohod {@link withCrossing}. `null`: tahle verze aplikace ho ukázat neumí.
 * `assistant` (#457) musí dodat každý, kdo text karty ukazuje; výchozí stačí jen tomu, kdo se ptá na volby.
 */
export function faceOf(proposal: OpenProposal, reader: ReaderGender = null, assistant: Assistant = defaultAssistant, registry: ProposalRegistry = conversationProposals): ProposalFace | null {
  if (!Object.hasOwn(registry, proposal.type)) return null;
  const module = registry[proposal.type] as (proposal: OpenProposal, reader: ReaderGender, assistant: Assistant) => ProposalFace | null;
  const own = module(proposal, reader, assistant);
  const face = own && withCrossing(withEnquiry(own, proposal), proposal);

  return face && (statusFaces.get(proposal.status)?.(face) ?? face);
}

export const isKnownProposal = (proposal: OpenProposal) => faceOf(proposal) !== null;

/** Co se s návrhem na tomhle telefonu právě děje; drží `useProposals`, ať to přežije odpojení karty. */
export type ProposalState = {
  /** Popisek volby, která se odesílá. */
  readonly busy: string | null;
  /** Proč volba neprošla; ťuknutí ji zkusí znovu. */
  readonly failure: string | null;
  /** Návrh je vyřízený: věta, která po něm v rozhovoru zůstane. */
  readonly outcome: string | null;
};

/** Prvek karty, na který může přejít čtečka. */
export type CardAnchor = ComponentRef<typeof View>;

type Props = {
  readonly proposal: OpenProposal;
  readonly state: ProposalState;
  /** Návrh přišel, když je rozhovor otevřený: karta vyjede a zazáří. */
  readonly arriving: boolean;
  readonly onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void;
  /** Přepsané položky karty (#1510); bez něj karta položky jen ukazuje. `true`: server úpravu vzal. */
  readonly onReviseLines?: ((proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[]) => Promise<boolean> | false) | undefined;
  /** Náhled karty dohod po výběru (#2538); bez něj karta s víc dohodami jen čte. */
  readonly onPreview?: PreviewAgreements | undefined;
  /** Otevře místnost zákazníka podle `room_id` návrhu; s `writing` rovnou k psaní („Napíšu sám“, #184). */
  readonly onOpenRoom: (roomId: string, opening?: RoomOpening) => void;
  /** Odkaz na první prvek karty, který čtečka přečte: větu, a kde věta není, rám widgetu. */
  readonly anchor?: Ref<CardAnchor>;
  /** Rod toho, kdo čte (#992), pro věty a volby, které o čtenáři mluví; bez něj se mluví jako dosud. */
  readonly reader?: ReaderGender;
  /** Karta, ke které se odpovídá (7j): je k odpovědi připojená a co udělá ťuknutí na ni. Bez něj se nepřipojuje. */
  readonly reply?: CardReplyAttachment | undefined;
  /** Karty v rozhovoru, na které návrh odkazuje (#1726). Bez něj se odkazy neukážou. */
  readonly cardLinks?: CardLinks | undefined;
  /** „Otevřít PDF“ dokladu, který vyřízená karta vystavila (#1508): stojí pod stopou. */
  readonly issuedPdf?: ReactNode;
  /** Jméno k číslu z kontaktů telefonu (#238); stojí pod větou karty, která číslo nese (`contactPhone`). */
  readonly contactName?: (phone: string) => ReactNode;
};

/** Jak se místnost z karty otevírá: `writing` dá kurzor rovnou do pole pro zprávu (17b). */
export type RoomOpening = { readonly writing: true };

/** Odkazy na jiné karty v rozhovoru: je karta v načteném rozhovoru, a posun k ní. */
export type CardLinks = { readonly has: (proposalId: string) => boolean; readonly open: (proposalId: string) => void };

/** Co karta potřebuje, aby šla připojit k odpovědi vlastními slovy. */
export type CardReplyAttachment = { readonly attached: boolean; readonly onToggle: () => void };

/**
 * Návrh v rozhovoru: věta Báry, karta z modulu druhu, pod ní schválení a odpovědi (7j, 28a).
 * Vyřízený návrh se složí do stopy.
 * Pod stopou karty, která vystavila doklad, je „Otevřít PDF“ (`issuedPdf`, #1508).
 * Návrh s místností (`room_id`) má pod kartou „Otevřít místnost“
 * (#547): jedno místo pro všechny druhy, moduly o ní nevědí; vedle ní kontakt, který zákazník uvedl
 * sám (#804). Nic neposílá, jen přejde na obrazovku, takže nečeká na signál ani na rozběhlou odpověď
 * (ADR 0043). Místo realizace zakázky termínu nebo poptávek zákazníka (#867) je na kartě, kde
 * řemeslník rozhoduje, i bez místnosti: termín zakázky zákazníka, který ještě nenapsal, místnost
 * nemá a adresu má. Bez signálu jsou schválení i odpovědi neaktivní: jedno místo pro všechny druhy,
 * moduly o signálu nevědí. Kartu, na kterou server bere odpověď vlastními slovy (`free_text_field`),
 * jde ťuknutím připojit k liště (7j, #1084): co pak řemeslník napíše, patří jí. Formulář karta nemá.
 * Připojení nic neposílá, jde proto i bez signálu; jen během rozběhlé odpovědi ne.
 *
 * Místo zakázky, jejíž poptávku karta nese (`enquiry`), je mezi fakty v kartě (#1199) a pod kartou
 * se neopakuje; místa jiných zakázek z `job_sites` pod kartou zůstávají.
 *
 * Co tah stihl zapsat (`done`, #1726), je pod větou jako hotové věty od serveru. Na karty, na které návrh odkazuje
 * (`cards`), vede pod kartou tlačítko za každou, která je v načteném rozhovoru: posune k ní, nic neposílá, jde
 * proto i bez signálu.
 * Karta, jejíž schválení pošle zákazníkovi zprávu (`toCustomer`), nad sebou upozorní na zákaz kontaktu (#1038),
 * ať to řemeslník vidí před schválením; schválit jde dál.
 * Karta se zprávou zákazníka (`customer_message`) má vedle ní „Napíšu sám“ (#184): otevře tutéž místnost rovnou
 * s psaním (17b). Na kartu neodpovídá a nic neposílá, návrh čeká dál; co řemeslník v místnosti napíše, odejde
 * jeho slovy pod jeho jménem.
 */
export function ProposalCard({ proposal, state, arriving, onChoose, onReviseLines, onPreview, onOpenRoom, anchor, reader = null, reply, cardLinks, issuedPdf, contactName }: Props) {
  const assistant = useAssistant();
  const online = useOnline();
  const { face, edit, failure } = useAgreementCard(proposal, faceOf(proposal, reader, assistant), state.busy !== null || !online, onPreview);
  const editing = useMemo(
    () => (onReviseLines ? { busy: state.busy !== null || !online, revise: async (version: number, lines: readonly CardLine[]) => (await onReviseLines(proposal, version, lines)) === true } : null),
    [onReviseLines, online, proposal, state.busy],
  );
  if (state.outcome !== null)
    return (
      <View style={styles.proposal}>
        <Widget kind="trace" content={{ text: state.outcome }} />
        {issuedPdf}
      </View>
    );
  if (face === null) return null;
  const locked = state.busy !== null || !online;
  const hint = online ? undefined : offlineMessage;
  const { room_id: roomId, enquiry } = proposal;
  // Místo zakázky, jejíž poptávku karta nese, je už v kartě mezi fakty (#1199).
  const sites = (proposal.job_sites ?? []).filter(({ id }) => id !== enquiry?.job_id);
  const attachment =
    reply && proposal.free_text_field !== null
      ? { attached: reply.attached, onPress: reply.onToggle, hint: reply.attached ? proposalTexts.reply.detachHint : proposalTexts.reply.attachHint, disabled: state.busy !== null }
      : undefined;
  const { sentence, note, contactPhone, done = [], cards = [], widget, approval, replies, toCustomer = false, failureAction, beforeChoices, afterChoices } = face;
  const allowance = approval?.allowance;
  // „Napíšu sám“ patří ke kartě zprávy: té, která nese slova zákazníka (`customer_message`).
  const writable = (proposal.customer_message ?? null) !== null;
  const linked = cardLinks === undefined ? [] : cards.filter(cardLinks.has);
  // „Upravit“ jen otevře výběr dohod (#2538), nic neposílá.
  const options = [...(edit ? [edit] : []), ...replies].map(({ label }) => ({ label }));
  const onReply = ({ label }: { readonly label: string }) => {
    if (label === edit?.label) return edit.onPress();
    const choice = replies.find((each) => each.label === label);
    if (choice) onChoose(proposal, choice);
  };

  return (
    <View style={styles.proposal}>
      {sentence ? <AssistantSentence ref={anchor} assistantName={assistant.name} text={sentence} /> : null}
      {contactPhone ? contactName?.(contactPhone) : null}
      {note ? <Text style={styles.note}>{note}</Text> : null}
      {proposal.signature_request ? <Text style={styles.note}>{proposalTexts.signatureWaiting}</Text> : null}
      {done.length > 0 ? (
        <View style={styles.done}>
          <Text style={styles.note}>{proposalTexts.done}</Text>
          {done.map((line, index) => (
            <Text key={index} style={styles.doneLine}>
              {line}
            </Text>
          ))}
        </View>
      ) : null}
      {toCustomer ? <ContactRefusedNotice person={proposal.customer} /> : null}
      {widget ? (
        <CardLinesContext.Provider value={editing}>
          <Widget
            {...widget}
            arriving={arriving}
            {...(sentence ? {} : { anchor })}
            attachment={attachment}
            choicesNote={beforeChoices}
            {...(approval
              ? {
                  approval: {
                    label: approval.label,
                    onPress: () => onChoose(proposal, approval),
                    disabled: locked || approval.unavailable !== undefined,
                    busy: state.busy === approval.label || allowance?.choices.some(({ label }) => state.busy === label) === true,
                    ...(allowance ? {
                      menu: {
                        explanation: proposalTexts.allowance(allowance.area, allowance.ends),
                        choices: allowance.choices.map((choice) => ({ label: choice.label, onPress: () => onChoose(proposal, choice) })),
                      },
                    } : {}),
                    accessibilityHint: hint ?? approval.unavailable,
                  },
                }
              : {})}
            {...(options.length > 0 ? { replies: { options, onReply, disabled: locked, hint } } : {})}
          />
        </CardLinesContext.Provider>
      ) : options.length > 0 ? (
        <SuggestedReplies replies={options} onReply={onReply} disabled={locked} hint={hint} />
      ) : null}
      {afterChoices ? <Text style={styles.note}>{afterChoices}</Text> : null}
      {state.failure ?? failure ? <InfoStrip kind="warning" message={state.failure ?? failure ?? ''} /> : null}
      {failureAction && state.failure === failureAction.message ? (
        <View style={styles.room}>
          <Button variant="secondary" size="M" label={failureAction.label} onPress={failureAction.open} />
        </View>
      ) : null}
      {linked.length > 0 && cardLinks ? (
        <View style={styles.room}>
          {linked.map((id, index) => (
            <Button key={id} variant="secondary" size="M" label={proposalTexts.waitingCard(index + 1, linked.length)} onPress={() => cardLinks.open(id)} />
          ))}
        </View>
      ) : null}
      {roomId === null && sites.length === 0 ? null : (
        <View style={styles.room}>
          <JobSites jobs={sites} />
          <UnverifiedContacts contacts={proposal.customer?.unverified_contacts ?? []} />
          {roomId === null || !writable ? null : <Button variant="secondary" size="M" icon="chatText" label={proposalTexts.writeMyself} accessibilityHint={proposalTexts.writeMyselfHint} onPress={() => onOpenRoom(roomId, { writing: true })} />}
          {roomId === null ? null : <Button variant="secondary" size="M" icon="usersThree" label={proposalTexts.openRoom} onPress={() => onOpenRoom(roomId)} />}
        </View>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  proposal: { gap: spacing.m },
  note: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
  done: { gap: spacing.xs },
  doneLine: { ...typography.body, ...textColorStyle(colors.text.ink) },
  room: { alignItems: 'flex-start', gap: spacing.s },
});
