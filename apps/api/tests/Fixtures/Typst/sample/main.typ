// Testovací šablona rendereru PDF (#1448): písma z repa, text a řádky z dat, příloha podle dat.
// Řádků může být na víc stran. Šablona dokladu podle designu je až #1450.
#let data = json("data.json")

#set document(title: data.title)
#set page(paper: "a4", footer: context align(center)[Strana #counter(page).get().first() z #counter(page).final().first()])
#set text(font: "Plus Jakarta Sans", lang: "cs")

// Typst 0.15.1 pojmenuje proměnné písmo podle výchozí instance (`typst fonts --variants`).
#text(font: "Bricolage Grotesque 96pt", weight: "bold", size: 20pt)[#data.title]

#data.body

#table(
  columns: (auto, 1fr),
  table.header[*Č.*][*Položka*],
  ..data.lines.enumerate(start: 1).map(((i, line)) => (str(i), line)).flatten(),
)

#for name in data.attachments {
  pdf.attach("attachments/" + name, relationship: "alternative", mime-type: "text/xml", description: "Příloha " + name)
}
