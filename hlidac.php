<?php
/**
 * Hlídač levných zpátečních letenek – Ryanair + Wizz Air, jen přímé lety.
 *
 * Hlídá jednu dvojici zemí: z domovské země ('home') do cílové ('destination')
 * a zpět, s pobytem v zadaném rozmezí nocí. Obě letenky musí být pod limitem.
 * Letiště se zjistí automaticky (např. CZ = Praha, Brno, Ostrava, Pardubice).
 *
 * Práce je rozdělená do krátkých dávek ('max_sekund_behu'), protože webhosting
 * typu WEDOS dlouhé požadavky utne (chyba 503). Každé spuštění zpracuje kus fronty
 * a uloží si postup, další spuštění naváže. Po dokončení průchodu („cyklu“) odejde
 * jeden e-mail s novými nabídkami. Další cyklus začne nejdřív za 'novy_cyklus_po_hodinach'.
 *
 * Přes web (v config.php musí být vyplněný 'web_klic'):
 *   hlidac.php?klic=TAJNY                 běžný běh (tuto adresu dej do cronu)
 *   hlidac.php?klic=TAJNY&nanecisto       jedna dávka nanečisto – vypíše nalezené, nic neukládá
 *   hlidac.php?klic=TAJNY&novy            vynutí nový cyklus hned (zahodí rozpracovaný)
 *   hlidac.php?klic=TAJNY&reset           zapomene odeslané nabídky, hned projde vše a pošle
 *                                         kompletní e-mail; pak zase jen změny
 *   hlidac.php?klic=TAJNY&test-email      zkušební e-mail
 *
 * Z příkazové řádky totéž: php hlidac.php [--nanecisto] [--novy] [--reset] [--test-email]
 *
 * Používá neoficiální veřejná API aerolinek – mohou se kdykoli změnit.
 */

declare(strict_types=1);

// --- Adresy API (přepsatelné kvůli testům) ----------------------------------
defined('RYANAIR_AIRPORTS') || define('RYANAIR_AIRPORTS', 'https://www.ryanair.com/api/views/locate/5/airports/en/active');
defined('RYANAIR_ROUTES')   || define('RYANAIR_ROUTES',   'https://www.ryanair.com/api/views/locate/searchWidget/routes/en/airport/%s');
defined('RYANAIR_PER_DAY')  || define('RYANAIR_PER_DAY',  'https://www.ryanair.com/api/farfnd/v4/oneWayFares/%s/%s/cheapestPerDay');
defined('WIZZ_HOME')        || define('WIZZ_HOME',        'https://www.wizzair.com/en-gb');
defined('WIZZ_API_HOST')    || define('WIZZ_API_HOST',    'https://be.wizzair.com');
defined('WIZZ_DEFAULT_VER') || define('WIZZ_DEFAULT_VER', '29.14.0');
defined('CNB_KURZY')        || define('CNB_KURZY',        'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt');
defined('HLIDAC_CONFIG')    || define('HLIDAC_CONFIG',    __DIR__ . '/config.php');
defined('HLIDAC_DATA')      || define('HLIDAC_DATA',      __DIR__ . '/data');

const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
const MAX_POKUSU = 3;

date_default_timezone_set('Europe/Prague');
$cfg = require HLIDAC_CONFIG;

// --- Ochrana při spuštění přes web -------------------------------------------
if (PHP_SAPI !== 'cli') {
    $klic = (string)($cfg['web_klic'] ?? '');
    if ($klic === '' || !hash_equals($klic, (string)($_GET['klic'] ?? ''))) {
        http_response_code(403);
        exit('Zakázáno');
    }
    header('Content-Type: text/plain; charset=utf-8');
}
@set_time_limit(120);
ignore_user_abort(true);

$argv = $argv ?? [];
$prepinac = fn(string $n) => in_array("--$n", $argv, true) || isset($_GET[$n]);

priprav_data_adresar();

if ($prepinac('test-email')) {
    $ok = posli_email($cfg, 'Hlídač letenek – zkušební e-mail', '<p>Funguje to. ✈️</p>');
    loguj($ok ? 'Zkušební e-mail odeslán na ' . $cfg['email_komu'] : 'mail() selhal – zkontroluj nastavení hostingu');
    exit($ok ? 0 : 1);
}

// Zámek proti souběžnému běhu
$zamek = fopen(HLIDAC_DATA . '/hlidac.lock', 'c');
if (!$zamek || !flock($zamek, LOCK_EX | LOCK_NB)) {
    loguj('Jiná instance už běží, končím.');
    exit(0);
}

hlavni(normalizuj_cfg($cfg), $prepinac('nanecisto'), $prepinac('novy') || $prepinac('reset'), $prepinac('reset'));


// =============================================================================
// Hlavní běh – fronta úloh zpracovávaná po dávkách
// =============================================================================

function normalizuj_cfg(array $cfg): array
{
    $cfg['home'] = strtoupper(trim((string)$cfg['home']));
    $cfg['destination'] = strtoupper(trim((string)$cfg['destination']));
    $n = array_map('intval', (array)$cfg['noci']);
    $cfg['noci'] = [min($n), max($n)];
    return $cfg;
}

function popis_trasy(array $cfg): string
{
    return "{$cfg['home']}→{$cfg['destination']}→{$cfg['home']}";
}

function hlavni(array $cfg, bool $naNecisto, bool $vynutitNovy, bool $reset = false): void
{
    $start = microtime(true);
    $rozpocet = max(5, (int)($cfg['max_sekund_behu'] ?? 25));

    $stav = $naNecisto ? ['oznameno' => []] : nacti_stav();

    // Reset nebo změna trasy v konfiguraci: zapomenout oznámené nabídky i rozpracovaný cyklus.
    if ($reset && !$naNecisto) {
        loguj('Reset: seznam odeslaných nabídek smazán, příští e-mail bude kompletní.');
    }
    if (!$naNecisto && ($reset || ($stav['trasa'] ?? '') !== popis_trasy($cfg))) {
        $stav = ['oznameno' => [], 'trasa' => popis_trasy($cfg)];
    }

    // --- Začít nový cyklus? -------------------------------------------------
    if ($naNecisto || $vynutitNovy || empty($stav['cyklus'])) {
        $interval = (float)($cfg['novy_cyklus_po_hodinach'] ?? 12) * 3600;
        $zbyva = (int)($stav['cyklus_start'] ?? 0) + $interval - time();
        if (!$naNecisto && !$vynutitNovy && $zbyva > 0) {
            loguj(sprintf('Cyklus je hotový, další začne za %.1f h.', $zbyva / 3600));
            return;
        }
        $stav['cyklus'] = novy_cyklus($cfg);
        $stav['cyklus_start'] = time();
        loguj(sprintf('Nový cyklus: %s, %d–%d nocí, limit %d Kč za letenku, %d měsíců dopředu',
            popis_trasy($cfg), $cfg['noci'][0], $cfg['noci'][1], $cfg['limit_kc'], $cfg['mesicu_dopredu']));
    }

    // --- Zpracovat dávku úloh -----------------------------------------------
    $ctx = ['wizz' => null];
    $hotovo = 0;
    while ($stav['cyklus']['fronta'] && microtime(true) - $start < $rozpocet) {
        $ukol = array_shift($stav['cyklus']['fronta']);
        $aer = str_starts_with($ukol['typ'], 'ry') ? 'Ryanair' : 'Wizz Air';
        try {
            proved_ukol($ukol, $cfg, $stav['cyklus'], $ctx);
            $hotovo++;
        } catch (BlokaceException $e) {
            $stav['cyklus']['chyby'][] = "$aer: " . $e->getMessage();
            odeber_ukoly($stav['cyklus'], substr($ukol['typ'], 0, 2));
            loguj("CHYBA $aer: {$e->getMessage()} – zbytek úloh této aerolinky v cyklu vynechávám");
        } catch (Throwable $e) {
            $ukol['pokusy'] = ($ukol['pokusy'] ?? 0) + 1;
            loguj("Chyba úlohy {$ukol['typ']} (pokus {$ukol['pokusy']}): {$e->getMessage()}");
            if ($ukol['pokusy'] < MAX_POKUSU) {
                array_unshift($stav['cyklus']['fronta'], $ukol);   // zkusit znovu při dalším spuštění
                if (!$naNecisto) {
                    uloz_stav($stav);
                }
                break;
            }
            $stav['cyklus']['chyby'][] = "$aer: " . $e->getMessage();
            if (str_ends_with($ukol['typ'], 'start')) {
                odeber_ukoly($stav['cyklus'], substr($ukol['typ'], 0, 2));
            }
        }
        if (!$naNecisto) {
            uloz_stav($stav);   // průběžně – kdyby hosting proces utnul
        }
    }

    $zbyva = count($stav['cyklus']['fronta']);
    loguj(sprintf('Dávka: %d úloh za %.1f s, ve frontě zbývá %d, jednosměrných letenek pod limitem zatím %d.',
        $hotovo, microtime(true) - $start, $zbyva, count($stav['cyklus']['ceny'])));

    $cesty = sparuj($stav['cyklus']['ceny'], $cfg);

    if ($naNecisto) {
        foreach ($cesty as $c) {
            loguj(sprintf('%5d Kč  %s %s→%s %s %s | zpět %s %s→%s %s %s | %d %s%s',
                $c['celkem'],
                $c['tam']['datum'], $c['tam']['z'], $c['tam']['do'], $c['tam']['aerolinka'], $c['tam']['cena'],
                $c['zpet']['datum'], $c['zpet']['z'], $c['zpet']['do'], $c['zpet']['aerolinka'], $c['zpet']['cena'],
                $c['noci'], sklonuj($c['noci'], 'noc', 'noci', 'nocí'), $c['dalsi'] ? " (+{$c['dalsi']} další návraty)" : ''));
        }
        loguj(sprintf('Nanečisto: %d zpátečních kombinací%s. Nic se neodesílá ani neukládá.',
            count($cesty), $zbyva ? " (jen z první dávky, zbylo $zbyva úloh)" : ''));
        return;
    }

    if ($zbyva) {
        loguj('Pokračuje při dalším spuštění.');
        return;
    }

    // --- Cyklus dokončen: e-mail a úklid --------------------------------------
    $dnes = date('Y-m-d');
    $chyby = array_values(array_unique($stav['cyklus']['chyby']));

    $nove = [];
    $aktualni = [];
    foreach ($cesty as $c) {
        $k = klic_letu($c['tam']);
        $aktualni[$k] = true;
        if (!isset($stav['oznameno'][$k]) || $c['celkem'] < $stav['oznameno'][$k]) {
            $nove[] = $c;
        }
    }
    // Úklid: odletěné pryč; nabídky, které zmizely, zapomenout (při novém zlevnění přijdou znovu).
    // Když některá aerolinka selhala, nezapomínat nic – chybějící data neznamenají zdražení.
    foreach (array_keys($stav['oznameno']) as $k) {
        if (explode('|', $k)[3] < $dnes || (!$chyby && !isset($aktualni[$k]))) {
            unset($stav['oznameno'][$k]);
        }
    }

    if ($nove) {
        $predmet = sprintf('✈ %s: %d %s od %d Kč', popis_trasy($cfg),
            count($nove), sklonuj(count($nove), 'zpáteční let', 'zpáteční lety', 'zpátečních letů'), $nove[0]['celkem']);
        $html = html_cest($nove, $cfg);
        if ($chyby) {
            $html .= '<p style="color:#a00;font-size:12px">Některé aerolinky se nepodařilo projít: '
                . htmlspecialchars(implode('; ', $chyby)) . '</p>';
        }
        if (!posli_email($cfg, $predmet, $html)) {
            loguj('CHYBA: mail() selhal, zkusím to znovu při dalším spuštění.');
            uloz_stav($stav);
            return;
        }
        foreach ($nove as $c) {
            $stav['oznameno'][klic_letu($c['tam'])] = $c['celkem'];
        }
        loguj('E-mail odeslán, zpátečních kombinací: ' . count($nove));
    } else {
        loguj('Cyklus hotový, nic nového.');
        if ($chyby && ($stav['chyba_den'] ?? '') !== $dnes) {
            posli_email($cfg, '⚠ Hlídač letenek: chyba',
                '<p>Při posledním průchodu se nepodařilo stáhnout ceny:</p><ul><li>' .
                implode('</li><li>', array_map('htmlspecialchars', $chyby)) . '</li></ul>' .
                '<p>Nejspíš se změnilo API aerolinky nebo nás dočasně blokuje.</p>');
            $stav['chyba_den'] = $dnes;
        }
    }

    loguj(sprintf('Cyklus trval %.1f h.', (time() - (int)$stav['cyklus_start']) / 3600));
    $stav['cyklus'] = null;
    uloz_stav($stav);
}

function novy_cyklus(array $cfg): array
{
    $fronta = [];
    if (!empty($cfg['aerolinky']['ryanair'])) {
        $fronta[] = ['typ' => 'ry_start'];
    }
    if (!empty($cfg['aerolinky']['wizzair'])) {
        $fronta[] = ['typ' => 'wz_start'];
    }
    return ['fronta' => $fronta, 'mista' => [], 'ceny' => [], 'chyby' => []];
}

/**
 * Ke každé trase přidá úlohy po měsících: tam N měsíců, zpět N+1 (aby se našly
 * i návraty z cest, které začínají na konci posledního měsíce).
 */
function naplanuj_trasy(array &$cyklus, array $cfg, string $prefix, array $trasy): void
{
    $n = (int)$cfg['mesicu_dopredu'];
    foreach ($trasy as [$z, $do, $smer]) {
        foreach (mesice($smer === 'tam' ? $n : $n + 1) as [$od, $doData, $prvni]) {
            $cyklus['fronta'][] = ['typ' => "{$prefix}_ceny", 'z' => $z, 'do' => $do,
                                   'od' => $od, 'dodata' => $doData, 'prvni' => $prvni];
        }
    }
}

function proved_ukol(array $u, array $cfg, array &$cyklus, array &$ctx): void
{
    switch ($u['typ']) {
        case 'ry_start':
            [$trasy, $mista] = ryanair_trasy($cfg);
            $cyklus['mista'] += $mista;
            naplanuj_trasy($cyklus, $cfg, 'ry', $trasy);
            loguj('Ryanair: ' . popis_tras($trasy));
            return;

        case 'wz_start':
            [$trasy, $mista] = wizz_trasy($cfg, wizz_relace($cfg, $ctx));
            $cyklus['mista'] += $mista;
            naplanuj_trasy($cyklus, $cfg, 'wz', $trasy);
            loguj('Wizz Air: ' . popis_tras($trasy));
            return;

        case 'ry_ceny':
            $lety = ryanair_ceny($cfg, $u, $cyklus['mista']);
            break;

        case 'wz_ceny':
            $lety = wizz_ceny($cfg, wizz_relace($cfg, $ctx), $u, $cyklus['mista']);
            break;

        default:
            return;
    }
    foreach ($lety as $l) {
        $k = klic_letu($l);
        if ($l['cena'] < ($cyklus['ceny'][$k]['cena'] ?? PHP_INT_MAX)) {
            $cyklus['ceny'][$k] = $l;
        }
    }
}

function popis_tras(array $trasy): string
{
    $tam = array_map(fn($t) => "{$t[0]}→{$t[1]}", array_filter($trasy, fn($t) => $t[2] === 'tam'));
    return $tam ? count($tam) . ' tras (' . implode(', ', $tam) . ') + zpáteční' : 'žádné přímé lety';
}

function klic_letu(array $l): string
{
    return "{$l['aerolinka']}|{$l['z']}|{$l['do']}|{$l['datum']}";
}

function odeber_ukoly(array &$cyklus, string $prefix): void
{
    $cyklus['fronta'] = array_values(array_filter($cyklus['fronta'],
        fn($u) => !str_starts_with($u['typ'], $prefix)));
}


// =============================================================================
// Párování tam + zpět
// =============================================================================

/**
 * Ke každému letu tam najde nejlevnější návrat v rozmezí nocí.
 * Lety tam bez levného návratu vypadnou. Aerolinky se mohou kombinovat.
 */
function sparuj(array $ceny, array $cfg): array
{
    [$minNoci, $maxNoci] = $cfg['noci'];
    $stejneDoma = !empty($cfg['stejne_letiste_doma']);
    $stejneVCili = !empty($cfg['stejne_letiste_v_cili']);

    $tam = [];
    $zpet = [];
    foreach ($ceny as $l) {
        if ($l['zeme_z'] === $cfg['home'] && $l['zeme_do'] === $cfg['destination']) {
            $tam[] = $l;
        } elseif ($l['zeme_z'] === $cfg['destination'] && $l['zeme_do'] === $cfg['home']) {
            $zpet[] = $l;
        }
    }

    $cesty = [];
    foreach ($tam as $t) {
        $odlet = new DateTimeImmutable($t['datum']);
        $kandidati = [];
        foreach ($zpet as $r) {
            if (($stejneVCili && $r['z'] !== $t['do']) || ($stejneDoma && $r['do'] !== $t['z'])) {
                continue;
            }
            $noci = (int)$odlet->diff(new DateTimeImmutable($r['datum']))->format('%r%a');
            if ($noci >= $minNoci && $noci <= $maxNoci) {
                $kandidati[] = [$r, $noci];
            }
        }
        if (!$kandidati) {
            continue;
        }
        // Nejlevnější návrat; při shodné ceně delší pobyt
        usort($kandidati, fn($a, $b) => [$a[0]['cena'], -$a[1]] <=> [$b[0]['cena'], -$b[1]]);
        [$r, $noci] = $kandidati[0];
        $cesty[] = [
            'tam'    => $t,
            'zpet'   => $r,
            'noci'   => $noci,
            'celkem' => $t['cena'] + $r['cena'],
            'dalsi'  => count($kandidati) - 1,
        ];
    }
    usort($cesty, fn($a, $b) => [$a['celkem'], $a['tam']['datum']] <=> [$b['celkem'], $b['tam']['datum']]);
    return $cesty;
}


// =============================================================================
// Ryanair
// =============================================================================

/** @return array{0: list<array{0:string,1:string,2:string}>, 1: array} [trasy [z, do, smer], místa] */
function ryanair_trasy(array $cfg): array
{
    $mista = [];
    $doma = [];
    foreach (http_json('GET', RYANAIR_AIRPORTS, $cfg) as $a) {
        $zeme = strtoupper((string)($a['country']['code'] ?? ''));
        if (!empty($a['code']) && $zeme === $cfg['home']) {
            $doma[] = $a['code'];
            $mista[$a['code']] = ['mesto' => $a['city']['name'] ?? $a['name'] ?? $a['code'], 'zeme' => $zeme];
        }
    }
    if (!$doma) {
        loguj("Ryanair: v zemi {$cfg['home']} nemá žádné letiště");
        return [[], $mista];
    }
    $trasy = [];
    foreach ($doma as $kod) {
        foreach (http_json('GET', sprintf(RYANAIR_ROUTES, $kod), $cfg) as $r) {
            $a = $r['arrivalAirport'] ?? null;
            $zeme = strtoupper((string)($a['country']['code'] ?? ''));
            if ($a && !empty($a['code']) && $zeme === $cfg['destination']) {
                $mista[$a['code']] = ['mesto' => $a['city']['name'] ?? $a['name'] ?? $a['code'], 'zeme' => $zeme];
                $trasy[] = [$kod, $a['code'], 'tam'];
                $trasy[] = [$a['code'], $kod, 'zpet'];
            }
        }
    }
    return [$trasy, $mista];
}

/** Ceny pod limitem na jedné trase v jednom měsíci. */
function ryanair_ceny(array $cfg, array $u, array $mista): array
{
    $res = http_json('GET', sprintf(RYANAIR_PER_DAY, $u['z'], $u['do']) . '?' . http_build_query([
        'outboundMonthOfDate' => $u['prvni'],
        'currency'            => 'CZK',
    ]), $cfg);

    $lety = [];
    foreach ($res['outbound']['fares'] ?? [] as $f) {
        if (!empty($f['soldOut']) || !empty($f['unavailable']) || empty($f['price'])) {
            continue;
        }
        $datum = (string)$f['day'];
        if ($datum < $u['od'] || $datum > $u['dodata']) {
            continue;
        }
        $kc = na_koruny((float)$f['price']['value'], (string)$f['price']['currencyCode']);
        if ($kc === null || $kc > $cfg['limit_kc']) {
            continue;
        }
        $lety[] = let('Ryanair', $u, $mista, $datum,
            isset($f['departureDate']) ? substr((string)$f['departureDate'], 11, 5) : '', $kc,
            'https://www.ryanair.com/cz/cs/trip/flights/select?' . http_build_query([
                'adults' => 1, 'teens' => 0, 'children' => 0, 'infants' => 0,
                'dateOut' => $datum, 'isReturn' => 'false',
                'originIata' => $u['z'], 'destinationIata' => $u['do'],
            ]));
    }
    return $lety;
}

function let(string $aerolinka, array $u, array $mista, string $datum, string $cas, float $kc, string $odkaz): array
{
    return [
        'aerolinka' => $aerolinka,
        'z'         => $u['z'],
        'do'        => $u['do'],
        'mesto_z'   => $mista[$u['z']]['mesto'] ?? $u['z'],
        'mesto_do'  => $mista[$u['do']]['mesto'] ?? $u['do'],
        'zeme_z'    => $mista[$u['z']]['zeme'] ?? '',
        'zeme_do'   => $mista[$u['do']]['zeme'] ?? '',
        'datum'     => $datum,
        'cas'       => $cas,
        'cena'      => (int)round($kc),
        'odkaz'     => $odkaz,
    ];
}


// =============================================================================
// Wizz Air
// =============================================================================

/** Relace (cookies + ověřovací token) – jednou za spuštění. */
function wizz_relace(array $cfg, array &$ctx): array
{
    if ($ctx['wizz'] !== null) {
        return $ctx['wizz'];
    }
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEFILE, '');

    $verze = WIZZ_DEFAULT_VER;
    try {
        [, $html] = http('GET', WIZZ_HOME, $cfg, null, ['Accept: text/html'], $ch);
        if (preg_match('~be\.wizzair\.com/(\d+\.\d+\.\d+)/Api~', $html, $m)) {
            $verze = $m[1];
        }
    } catch (Throwable $e) {
        loguj('Wizz: domovská stránka nedostupná, zkouším výchozí verzi API');
    }
    $w = ['ch' => $ch, 'api' => WIZZ_API_HOST . "/$verze/Api"];
    try {
        http('GET', "{$w['api']}/userSession/new", $cfg, null, wizz_hlavicky($w), $ch);
    } catch (Throwable $e) {
        loguj('Wizz: nepodařilo se získat token (' . $e->getMessage() . ')');
    }
    return $ctx['wizz'] = $w;
}

function wizz_hlavicky(array $w): array
{
    $h = ['Origin: https://www.wizzair.com', 'Referer: ' . WIZZ_HOME];
    foreach (curl_getinfo($w['ch'], CURLINFO_COOKIELIST) ?: [] as $radek) {
        $p = explode("\t", $radek);
        if (count($p) >= 7 && $p[5] === 'RequestVerificationToken') {
            $h[] = 'X-RequestVerificationToken: ' . $p[6];
        }
    }
    return $h;
}

/** @return array{0: list<array{0:string,1:string,2:string}>, 1: array} [trasy [z, do, smer], místa] */
function wizz_trasy(array $cfg, array $w): array
{
    $mapa = http_json('GET', "{$w['api']}/asset/map?languageCode=en-gb", $cfg, null, wizz_hlavicky($w), $w['ch']);
    $stanice = [];
    $metropole = [];
    foreach ($mapa['cities'] ?? [] as $c) {
        $stanice[$c['iata']] = $c;
        if (!empty($c['mac'])) {
            $metropole[$c['mac']] = true;
        }
    }
    if (!$stanice) {
        throw new RuntimeException('prázdná mapa sítě (změnilo se API?)');
    }
    // Souhrnné „stanice“ za celou metropoli (např. ROM = Rome All Airports) nejsou skutečná letiště.
    $skutecne = fn($s) => $s && empty($s['isFakeStation']) && !isset($metropole[$s['iata']]);

    $mista = [];
    $trasy = [];
    foreach ($stanice as $h) {
        if (!$skutecne($h) || strtoupper((string)($h['countryCode'] ?? '')) !== $cfg['home']) {
            continue;
        }
        foreach ($h['connections'] ?? [] as $spoj) {
            $d = $stanice[$spoj['iata']] ?? null;
            if (!$skutecne($d) || strtoupper((string)($d['countryCode'] ?? '')) !== $cfg['destination']) {
                continue;
            }
            foreach ([$h, $d] as $s) {
                $mista[$s['iata']] = ['mesto' => $s['shortName'] ?? $s['iata'], 'zeme' => strtoupper($s['countryCode'])];
            }
            $trasy[] = [$h['iata'], $d['iata'], 'tam'];
            $trasy[] = [$d['iata'], $h['iata'], 'zpet'];
        }
    }
    return [$trasy, $mista];
}

/** Ceny pod limitem na jedné trase v jednom měsíci. */
function wizz_ceny(array $cfg, array $w, array $u, array $mista): array
{
    $res = http_json('POST', "{$w['api']}/search/timetableV2", $cfg, [
        'flightList'  => [['departureStation' => $u['z'], 'arrivalStation' => $u['do'], 'from' => $u['od'], 'to' => $u['dodata']]],
        'priceType'   => 'regular',
        'adultCount'  => 1,
        'childCount'  => 0,
        'infantCount' => 0,
    ], wizz_hlavicky($w), $w['ch']);

    $lety = [];
    foreach ($res['outboundFlights'] ?? [] as $f) {
        if (($f['priceType'] ?? '') !== 'price' || !isset($f['price']['amount'])) {
            continue;   // vyprodáno / „zkontrolujte cenu“
        }
        $datum = substr((string)$f['departureDate'], 0, 10);
        if ($datum < $u['od'] || $datum > $u['dodata']) {
            continue;
        }
        $kc = na_koruny((float)$f['price']['amount'], (string)$f['price']['currencyCode']);
        if ($kc === null || $kc > $cfg['limit_kc']) {
            continue;
        }
        $cas = '';
        foreach ($f['departureDates'] ?? [] as $d) {
            if (!empty($d['isCheapestOfTheDay']) || $cas === '') {
                $cas = substr((string)($d['date'] ?? ''), 11, 5);
            }
        }
        $lety[] = let('Wizz Air', $u, $mista, $datum, $cas, $kc,
            "https://wizzair.com/cs-cz/booking/select-flight/{$u['z']}/{$u['do']}/$datum/null/1/0/0/null");
    }
    return $lety;
}


// =============================================================================
// E-mail – tabulka zpátečních cest
// =============================================================================

function html_cest(array $cesty, array $cfg): string
{
    // Systémové neproporcionální písmo (macOS, iOS, Windows, Android, Linux)
    $pismo = "font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,'Roboto Mono','Liberation Mono',monospace;font-size:14px";
    $fmtLet = function (array $l): string {
        static $dny = ['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'];
        $t = strtotime($l['datum']);
        return sprintf('<b>%s %s</b>%s<br>%s → %s<br><span style="color:#666">%s, %s</span> · <a href="%s">koupit</a>',
            $dny[(int)date('w', $t)], date('j. n.', $t), $l['cas'] ? ' ' . $l['cas'] : '',
            htmlspecialchars($l['mesto_z']), htmlspecialchars($l['mesto_do']),
            htmlspecialchars($l['aerolinka']), kc_html($l['cena']), htmlspecialchars($l['odkaz']));
    };
    $td = "style=\"$pismo;padding:8px 10px;vertical-align:top;border-bottom:1px solid #ddd\"";
    $r = '';
    foreach ($cesty as $c) {
        $r .= "<tr><td $td><b>" . kc_html($c['celkem']) . '</b><br>'
            . "<span style=\"color:#666\">{$c['noci']}&nbsp;" . sklonuj($c['noci'], 'noc', 'noci', 'nocí') . '</span></td>'
            . "<td $td>" . $fmtLet($c['tam']) . '</td>'
            . "<td $td>" . $fmtLet($c['zpet'])
            . ($c['dalsi'] ? "<br><span style=\"color:#888;font-size:12px\">+{$c['dalsi']} další možné návraty</span>" : '')
            . '</td></tr>';
    }
    return "<div style=\"$pismo\">"
        . sprintf('<p>Zpáteční lety <b>%s</b>, %d–%d nocí, každá letenka do <b>%s</b> (1 osoba):</p>',
            htmlspecialchars(popis_trasy($cfg)), $cfg['noci'][0], $cfg['noci'][1], kc_html((int)$cfg['limit_kc']))
        . "<table style=\"$pismo;border-collapse:collapse\">"
        . "<tr style=\"background:#f3f3f3;text-align:left\"><th $td>Celkem</th><th $td>Tam</th><th $td>Zpět</th></tr>"
        . $r . '</table>'
        . "<p style=\"$pismo;color:#888;font-size:12px\">U každého letu tam je nejlevnější návrat. Ceny se mění rychle – ověř si je na webu aerolinky.</p></div>";
}

/** Cena s nedělitelnými mezerami: 1&nbsp;049&nbsp;Kč */
function kc_html(int $castka): string
{
    return number_format($castka, 0, ',', '&nbsp;') . '&nbsp;Kč';
}


// =============================================================================
// HTTP
// =============================================================================

class BlokaceException extends RuntimeException {}

/** @return array{0:int,1:string} [HTTP kód, tělo] */
function http(string $metoda, string $url, array $cfg, ?array $telo = null, array $hlavicky = [], $ch = null): array
{
    $vlastni = $ch === null;
    $ch = $ch ?? curl_init();
    $h = array_merge(['Accept: application/json, text/plain, */*', 'Accept-Language: cs-CZ,cs;q=0.9,en;q=0.8'], $hlavicky);

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => UA,
    ]);
    if ($metoda === 'POST') {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($telo ?? new stdClass()));
    } else {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);

    for ($pokus = 1; ; $pokus++) {
        $body = curl_exec($ch);
        $kod = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $chyba = $body === false ? curl_error($ch) : '';
        usleep(max(0, (int)($cfg['prodleva_ms'] ?? 400)) * 1000);

        $docasna = $body === false || $kod >= 500;
        if (!$docasna || $pokus >= 3) {
            break;
        }
        sleep($pokus);
    }
    if ($vlastni) {
        curl_close($ch);
    }
    if ($body === false) {
        throw new RuntimeException("síťová chyba: $chyba");
    }
    return [$kod, (string)$body];
}

function http_json(string $metoda, string $url, array $cfg, ?array $telo = null, array $hlavicky = [], $ch = null): array
{
    [$kod, $body] = http($metoda, $url, $cfg, $telo, $hlavicky, $ch);
    if ($kod === 429 || $kod === 403) {
        throw new BlokaceException("HTTP $kod – aerolinka dotazy blokuje (ochrana proti botům / příliš mnoho dotazů)");
    }
    if ($kod < 200 || $kod >= 300) {
        throw new RuntimeException("HTTP $kod: " . mb_substr_bezpecne($body, 200));
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('odpověď není JSON: ' . mb_substr_bezpecne($body, 200));
    }
    return $data;
}


// =============================================================================
// Měny (kurzy ČNB)
// =============================================================================

function na_koruny(float $castka, string $mena): ?float
{
    static $kurzy = null;
    $mena = strtoupper($mena);
    if ($mena === 'CZK') {
        return $castka;
    }
    if ($kurzy === null) {
        $kurzy = [];
        try {
            [$kod, $txt] = http('GET', CNB_KURZY, ['prodleva_ms' => 0]);
            if ($kod === 200) {
                foreach (explode("\n", $txt) as $radek) {
                    $p = explode('|', trim($radek));
                    if (count($p) === 5 && is_numeric($p[2])) {
                        $kurzy[$p[3]] = (float)str_replace(',', '.', $p[4]) / (float)$p[2];
                    }
                }
            }
        } catch (Throwable $e) {
            loguj('Kurzy ČNB nedostupné: ' . $e->getMessage());
        }
    }
    if (!isset($kurzy[$mena])) {
        loguj("Neznámý kurz pro $mena, let přeskakuji");
        return null;
    }
    return $castka * $kurzy[$mena];
}


// =============================================================================
// E-mail
// =============================================================================

function posli_email(array $cfg, string $predmet, string $html): bool
{
    // HTML + textová verze (samotné HTML bez textu antispamy mírně penalizují)
    $text = html_entity_decode(strip_tags(preg_replace(
        ['~<br\s*/?>~i', '~</(p|tr|h\d|li)>~i', '~</t[dh]>~i', '~<a [^>]*href="([^"]+)"[^>]*>[^<]*</a>~i'],
        ["\n", "\n\n", "  |  ", '$1'],
        $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace("~\n{3,}~", "\n\n", $text));
    $hranice = 'hl-' . bin2hex(random_bytes(8));

    $hlavicky = implode("\r\n", [
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$hranice\"",
        'Date: ' . date('r'),   // vlastní datum – server hostingu ho jinak píše s posunutým časovým pásmem
        'From: =?UTF-8?B?' . base64_encode('Hlídač letenek') . '?= <' . $cfg['email_od'] . '>',
    ]);
    $telo = "--$hranice\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text))
        . "--$hranice\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>'))
        . "--$hranice--\r\n";
    return mail($cfg['email_komu'], '=?UTF-8?B?' . base64_encode($predmet) . '?=', $telo, $hlavicky,
        '-f' . $cfg['email_od']);
}


// =============================================================================
// Pomocné funkce
// =============================================================================

/** @return list<array{0:string,1:string,2:string}> [od, do, první den měsíce] */
function mesice(int $pocet): array
{
    $dnes = new DateTimeImmutable('today');
    $prvni = $dnes->modify('first day of this month');
    $out = [];
    for ($i = 0; $i < max(1, $pocet); $i++) {
        $m = $prvni->modify("+$i month");
        $out[] = [
            ($i === 0 ? $dnes : $m)->format('Y-m-d'),
            $m->modify('last day of this month')->format('Y-m-d'),
            $m->format('Y-m-d'),
        ];
    }
    return $out;
}

function priprav_data_adresar(): void
{
    if (!is_dir(HLIDAC_DATA)) {
        mkdir(HLIDAC_DATA, 0750, true);
    }
    $ht = HLIDAC_DATA . '/.htaccess';
    if (!file_exists($ht)) {
        file_put_contents($ht, "Require all denied\n");
    }
}

function nacti_stav(): array
{
    $f = HLIDAC_DATA . '/stav.json';
    $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($s) ? $s + ['oznameno' => []] : ['oznameno' => []];
}

function uloz_stav(array $stav): void
{
    $f = HLIDAC_DATA . '/stav.json';
    file_put_contents("$f.tmp", json_encode($stav, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    rename("$f.tmp", $f);
}

function loguj(string $zprava): void
{
    echo date('Y-m-d H:i:s') . ' ' . $zprava . PHP_EOL;
}

function sklonuj(int $n, string $jedna, string $dveAzCtyri, string $pet): string
{
    return $n === 1 ? $jedna : ($n >= 2 && $n <= 4 ? $dveAzCtyri : $pet);
}

function mb_substr_bezpecne(string $s, int $delka): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $delka) : substr($s, 0, $delka);
}
