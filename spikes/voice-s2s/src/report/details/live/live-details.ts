// Detaily režimů live a live-oai: delegace → backend (Haiku, nebo Responses model) → výsledek → první zvuk obsahu, přepisy obou stran po značkách
// (`self` = GPT-Live mluvil bez výsledku backendu: kandidát na vymýšlení, číst ručně).
import type { Row } from '../../../../../voice-latency/src/report/load.ts';
import { compareVerbatim } from '../../../metrics/verbatim.ts';
import { errorLines, toolLines } from '../common.ts';

/** Navazující delty téže strany a značky spojí do vět. */
function joinDeltas(rows: readonly Row[], type: string): { label: string; text: string }[] {
  const parts: { label: string; text: string }[] = [];
  for (const row of rows.filter((r) => r.type === type)) {
    const label = String(row.label ?? '');
    const last = parts.at(-1);
    if (last !== undefined && last.label === label) last.text += row.delta;
    else parts.push({ label, text: String(row.delta) });
  }
  return parts;
}

export function liveDetails(rows: readonly Row[]): string[] {
  const lines: string[] = [];
  const contentStarts = rows.filter((row) => row.type === 'bara_segment_start' && row.label === 'content').map((row) => row.start_at as number);
  // Režim live (stream): výsledek delegace je `delegation_result`, první věta odešla v `sent_at`.
  const streamed = rows.some((row) => row.type === 'delegation_result');
  for (const backend of rows.filter((row) => row.type === (streamed ? 'delegation_result' : 'backend'))) {
    const firstAudio = contentStarts.find((at) => at >= (backend.sent_at ?? Number.POSITIVE_INFINITY));
    const ready = streamed ? backend.sent_at : backend.done_at;
    lines.push(
      `delegace → ${backend.model ?? 'Haiku'}${backend.round ? ` kolo ${backend.round}` : ''} ${streamed ? 'první věta' : 'hotovo'} ${ready - backend.created_at} ms, → zvuk obsahu ${firstAudio === undefined ? '–' : `${firstAudio - ready} ms`}` +
        `${backend.superseded ? ' (zahozeno, přišla novější delegace)' : ''}; nástroje: ${(backend.tools ?? []).join(', ') || '–'}`,
      `   backend: ${backend.text}`,
    );
  }
  lines.push(`volající (přepis GPT-Live): ${joinDeltas(rows, 'transcript_in').map((part) => part.text).join('').trim()}`);
  for (const part of joinDeltas(rows, 'transcript_out')) lines.push(`Bára [${part.label}]: ${part.text.trim()}`);
  // Jak věrně GPT-Live řekl výsledek Haiku: úseky `content` popořadě proti odeslaným výsledkům.
  const sent = rows.filter((row) => row.type === (streamed ? 'delegation_result' : 'backend') && row.sent_at !== null && row.text !== '');
  const spoken = joinDeltas(rows, 'transcript_out').filter((part) => part.label === 'content');
  sent.forEach((backend, index) => {
    const said = spoken[index]?.text.trim();
    if (said === undefined) return;
    const verbatim = compareVerbatim(backend.text, said);
    lines.push(`věrnost ${index + 1}: WER ${verbatim.wordErrorRate.toFixed(2)} (backend ${verbatim.intendedWords} slov, Bára ${verbatim.spokenWords})`);
  });
  return [...lines, ...toolLines(rows), ...errorLines(rows)];
}
