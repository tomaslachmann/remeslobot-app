// Dokument firmy jako PDF/A-3b (#2286). Data skládá `Papers/Pdf/PaperPdf`: název, den verze, firma a zákazník jako strany
// dokladu (`PrintedParty`), bloky `(type, slots)` v pořadí, fotky podle ID souboru (jméno přílohy, nebo poznámka) a kdo má
// podepsat. Druh bloku je modul `blocks/<type>.typ` s funkcí `render(slots, images)`; tady se podle druhu nic nevětví.
// Společné části tištěných dokumentů jsou v `parts/` (odkazy na `document/parts`, renderer je zkopíruje jako soubory).
#import "parts/theme.typ": *
#import "parts/page.typ": document-page
#import "parts/head.typ": document-head
#import "parts/parties.typ": parties, party
#import "parts/printable.typ": printable

#let data = printable(json("data.json"))

#show: document-page.with(title: data.title, author: data.company.name, running: as-written(data.title))

#document-head(
  title: layout(region => as-written(data.title, width: region.width)),
  number-label: "datum",
  number: data.date,
)
#v(28pt)
#parties(party("Zhotovitel", data.company), party("Zákazník", data.customer))
#v(gutter)

#for part in data.blocks {
  import "blocks/" + part.type + ".typ": render
  v(12pt, weak: true)
  render(part.slots, data.images)
}

// Místo na podpis; záznam o podpisu přidá #2289.
#if data.signatures.len() > 0 {
  v(gutter)
  block(breakable: false, grid(
    columns: (1fr, 1fr),
    column-gutter: gutter,
    ..data.signatures.map(signature => {
      caption(signature.caption)
      v(56pt)
      line(length: 100%, stroke: 0.5pt + border)
      v(4pt, weak: true)
      text(size: 9.5pt, fill: muted, layout(region => as-written(signature.name, width: region.width)))
    }),
  ))
}
