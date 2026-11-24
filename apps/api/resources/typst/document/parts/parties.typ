// Strany dokumentu ve dvou sloupcích (design sekce 19). Strana má tvar `PrintedParty`: jméno, ulice,
// obec s PSČ, stát (jen zahraniční), IČO a DIČ; chybějící údaj se vynechá. `notes` jsou šedé řádky
// pod stranou, které dodá volající (např. „Není plátce DPH“).
#import "theme.typ": *

#let party(label, data, notes: ()) = {
  caption(label)
  v(6pt, weak: true)
  text(size: 13pt, weight: 700, breakable(data.name))
  set text(size: 10.5pt)
  for line in (data.street, data.city, data.at("country", default: none)) {
    if line != none and line != "" {
      linebreak()
      breakable(line)
    }
  }
  if data.at("ico", default: none) != none {
    linebreak()
    [IČO #data.ico]
  }
  if data.at("dic", default: none) != none {
    linebreak()
    [DIČ #data.dic]
  }
  for note in notes.filter(note => note != none) {
    linebreak()
    text(size: 10pt, fill: muted, note)
  }
}

#let parties(left, right) = grid(
  columns: (1fr, 1fr),
  column-gutter: gutter,
  left,
  right,
)
