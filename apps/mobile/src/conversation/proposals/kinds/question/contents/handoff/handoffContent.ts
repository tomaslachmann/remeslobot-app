import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent, QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';
import { customerMessageCard } from '@/conversation/proposals/customer/message/customerMessageCard';
import { amountOf, percentOf } from '@/text/figures';

type HandoffPayload = QuestionPayloadOf<'handoff'>;

type SentenceOf = (payload: HandoffPayload) => string;

const texts = proposalTexts.handoff;

/** Věta podle tématu předání (#712). Výše slevy může chybět, zákazník ji nemusel říct. */
const topicSentences: { readonly [Topic in NonNullable<HandoffPayload['topic_kind']>]: SentenceOf } = {
  // V procentech, nebo v korunách (#2444); server posílá nejvýš jedno.
  discount: ({ requested_discount_bp: basisPoints = null, requested_discount_amount: hellers = null }) => {
    if (basisPoints !== null) {
      return texts.discountOf(percentOf(basisPoints));
    }

    return hellers === null ? texts.discount : texts.discountOf(amountOf(hellers));
  },
  complaint: () => texts.complaint,
  work_date: () => texts.workDate,
  // Faktura je na kartě, jen když má zákazník právě jednu nezaplacenou (#1522); jinak věta bez čísla a částky.
  payment: ({ payment }) => (payment?.invoice ? texts.paymentOf(payment.invoice.number, amountOf(payment.invoice.outstanding, payment.invoice.currency)) : texts.payment),
  other: () => texts.sentence,
};

/** Bez tématu (předání zálohou tahu) a u tématu, které tahle verze aplikace nezná, zůstane obecná věta. */
const sentenceOf: SentenceOf = (payload) => {
  const { topic_kind: topic } = payload;

  return topic !== undefined && Object.hasOwn(topicSentences, topic) ? topicSentences[topic](payload) : texts.sentence;
};

/**
 * Předání: parťák tah nedokončil a řemeslník to musí vzít na sebe. Věta říká, o co jde (poslední
 * zpráva v kartě to říct nemusí, třeba „díky“). Server posílá odkazy a kód důvodu; odpovídá se vlastními
 * slovy. U slevy z odeslané nabídky server pošle i možnosti s částkou, které složil („Po slevě 10 %: 6 300 Kč“,
 * „Bez slevy: 7 000 Kč“, #64) a u platby volby „Zaplatil“, „Nezaplatil, připomeň“ a „Zatím nepřipomínat“ (#1522): karta je ukáže tak, jak přišly, a ťuknutí je odpověď. Pod větou karta, kdo a co chtěl (#645), když
 * ji výpis nese (`customer_message`); bez ní jen věta. Celou zkrácenou zprávu najde v místnosti, kam
 * vede „Otevřít místnost“ pod kartou (`ProposalCard`); `customer_message` chodí jen u návrhu z místnosti.
 * Když zákazník k předané věci nedostane šablonu předání (`customer_notified: false`), věta navíc pod
 * větou tématu řekne, že na tuhle věc odpověď zatím nemá; je stejná u všech témat. Návrh bez místnosti se žádného zákazníka netýká (třeba tah
 * řemeslníka), chybějící příznak nic netvrdí; v obou případech věta navíc není.
 * Po neúspěšném tahu (#1726) server pošle, co tah stihl zapsat (`done_writes`, hotové věty v pořadí zápisů), a karty
 * k rozhodnutí, které tah založil a pořád čekají (`waiting_cards`): karta věty ukáže, jak přišly, a na karty odkáže.
 * U předání se zprávou zákazníka je pod kartou vedle „Otevřít místnost“ i „Napíšu sám“ (#184, `ProposalCard`): místnost rovnou k psaní.
 * TODO(#731): kartu předání zavře server, pole pro odpověď se nepřidává.
 */
export const handoffContent: QuestionContent<'handoff'> = (payload, references) => ({
  sentence: sentenceOf(payload),
  ...(payload.done_writes?.length ? { done: payload.done_writes } : {}),
  // Na tutéž kartu jeden odkaz, v pořadí ze serveru; dvě stejné věty v `done_writes` jsou dva zápisy a zůstanou.
  ...(payload.waiting_cards?.length ? { cards: [...new Set(payload.waiting_cards)] } : {}),
  ...(payload.customer_notified === false && references.room_id !== null ? { note: texts.customerWithoutReply } : {}),
  ...(references.customer_message ? { widget: customerMessageCard(references.customer_message, proposalPerson(references)) } : {}),
  labelOf: (option) => option,
});
