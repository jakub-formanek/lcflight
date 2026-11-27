<?php
/**
 * Nastavení hlídače levných zpátečních letenek.
 */
return [
    // Trasa: z domovské země do cílové a zpět (ISO kódy států: CZ, PL, IT, ES, HU, …).
    // Letiště se zjistí sama, hlídají se jen přímé lety.
    'home'        => 'CZ',
    'destination' => 'PL',

    // Délka pobytu v nocích: od–do
    'noci' => [2, 5],

    // Maximální cena JEDNÉ letenky (Kč, 1 dospělý, bez zavazadla) – platí pro tam i zpět zvlášť
    'limit_kc' => 900,

    // Návrat na stejné letiště, odkud se letí (např. PRG → … → PRG, ne do Brna)
    'stejne_letiste_doma' => true,

    // Zpět ze stejného letiště, kam se přiletí (false = povolí např. tam do Gdaňsku, zpět z Krakova)
    'stejne_letiste_v_cili' => true,

    // Kolik měsíců dopředu hledat lety tam (Ryanair i Wizz prodávají zhruba rok dopředu)
    'mesicu_dopredu' => 12,

    // Které aerolinky hlídat (lety se mohou kombinovat – tam Ryanair, zpět Wizz)
    'aerolinky' => [
        'ryanair' => true,
        'wizzair' => true,
    ],

    // E-mail
    'email_komu' => 'tvuj@email.cz',
    'email_od'   => 'hlidac@tvoje-domena.cz',   // ideálně adresa na doméně hostingu, jinak může padat do spamu

    // Spouštění přes URL (webový cron hostingu): hlidac.php?klic=...
    // Prázdné = skript jde spustit jen z příkazové řádky (CLI cron).
    'web_klic' => '',

    // Pauza mezi dotazy na API v milisekundách (ať se chováme slušně)
    'prodleva_ms' => 400,

    // Jak dlouho smí trvat jedno spuštění (s). WEDOS: max_execution_time je 90 s, 50–60 je bezpečné.
    'max_sekund_behu' => 50,

    // Jak často začít nový průchod (hodiny). E-mail přijde po dokončení průchodu.
    'novy_cyklus_po_hodinach' => 12,
];
