# LCflight – hlídač levných zpátečních letenek

PHP skript, který hlídá levné **přímé** lety Ryanairu a Wizz Airu mezi dvěma zeměmi tam i zpět
(např. CZ → PL → CZ) a posílá e-mail s nabídkami. Inspirováno aplikací Circle.

- letiště v obou zemích se zjistí automaticky (pro CZ Praha, Brno, Ostrava, Pardubice)
- ke každému letu tam hledá nejlevnější návrat s pobytem v zadaném rozmezí nocí
- obě letenky musí být pod cenovým limitem; aerolinky se mohou kombinovat
- e-mail přijde jen s novými nebo zlevněnými nabídkami, nic se neopakuje
- práce je rozdělená do krátkých dávek, takže běží i na sdíleném webhostingu (WEDOS) s limitem běhu skriptu

## Instalace

1. Nahraj `hlidac.php` na webhosting (PHP 8.0+, rozšíření curl).
2. Zkopíruj `config.example.php` jako `config.php` a vyplň:
   - `home`, `destination` – ISO kódy zemí
   - `noci` – rozmezí délky pobytu, např. `[2, 5]`
   - `limit_kc` – maximální cena jedné letenky
   - `email_komu`, `email_od` – odesílatel ideálně na doméně hostingu
   - `web_klic` – tajný klíč pro spouštění přes URL
3. Ověř e-mail: `hlidac.php?klic=KLIC&test-email`
4. Vyzkoušej nanečisto: `hlidac.php?klic=KLIC&nanecisto`
5. Nastav cron (např. každou hodinu nebo 1× za 12 h) na `hlidac.php?klic=KLIC`.

Složka `data/` (stav, zámek) se vytvoří sama a je chráněná `.htaccess`.

## Parametry v URL

| Parametr      | Co dělá |
|---------------|---------|
| *(žádný)*     | běžný běh – zpracuje dávku, po dokončení průchodu pošle e-mail |
| `&nanecisto`  | jedna dávka, jen vypíše nalezené kombinace, nic neposílá ani neukládá |
| `&novy`       | spustí nový průchod hned (jinak nejdřív po `novy_cyklus_po_hodinach`) |
| `&reset`      | zapomene odeslané nabídky a pošle kompletní e-mail; pak zase jen změny |
| `&test-email` | pošle zkušební e-mail |

Z příkazové řádky totéž: `php hlidac.php --nanecisto` atd.

## Doručitelnost e-mailů

E-maily jdou přes PHP `mail()`. Aby nekončily ve spamu, doména odesílatele by měla mít SPF záznam,
pro WEDOS: `v=spf1 mx a include:_spf.we.wedos.net ~all`.

## Upozornění

Skript používá **neoficiální** veřejná API aerolinek (cenový kalendář Ryanairu, timetable Wizz Airu).
Mohou se kdykoli změnit nebo začít dotazy blokovat. Při úplném selhání přijde nanejvýš 1× denně
e-mail s chybou. Ceny jsou za 1 osobu s příručním zavazadlem; vždy si je ověř na webu aerolinky.
