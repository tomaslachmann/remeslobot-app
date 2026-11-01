---
status: proposed
---

# Online platba faktury zákazníkem až ve druhé vlně

V MVP zákazník platí převodem přes QR platbu (SPD). Ta je zdarma a v ČR pokrývá většinu plateb. Platba kartou nebo Apple Pay v portálu je odložená, protože peníze jdou řemeslníkovi, ne nám. Znamená to platební bránu s modelem marketplace (např. Stripe Connect, nebo GoPay či Comgate s účtem obchodníka pro každou firmu), KYC každého řemeslníka, poplatky a automatické párování s platbou (ADR 0004).

## Otevřené před implementací

- Výběr brány: pokrytí ČR, poplatky, onboarding OSVČ, výplaty na účet řemeslníka.
- Kdo nese poplatek (řemeslník, zákazník, nebo započtení do ceny).
- Zda Remeslobot bere z transakcí provizi.
- Vliv na předplatné (např. zahrnuto v tarifu nebo placený doplněk).
