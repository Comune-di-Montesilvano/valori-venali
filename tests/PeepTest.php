<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Formula PEEP (src/includes/peep.php): corrispettivo di trasformazione del
 * diritto di superficie (L. 448/1998 art. 31 c. 48) e di rimozione dei vincoli
 * (c. 49-bis, DM MEF 151/2020).
 *
 * Caso di riferimento: edificio 1 (PEEP n. 19, foglio 8 particella 998),
 * confrontato con l'API legacy del 2026-12-09. Dove i valori differiscono dal
 * legacy è per le correzioni decise (spec, "Correzioni rispetto al legacy").
 */
final class PeepTest extends TestCase
{
    private const DELTA = 1e-6;

    private static function roma(string $data): DateTimeImmutable
    {
        return new DateTimeImmutable($data, new DateTimeZone('Europe/Rome'));
    }

    /** Istante della chiamata legacy usata come riferimento (2026-12-09 ~11:27 Europe/Rome) */
    private static function istanteRiferimento(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@1796804835'))->setTimezone(new DateTimeZone('Europe/Rome'));
    }

    // ── Valore al mq ────────────────────────────────────────────────────

    public function testValoreMqEdificio1(): void
    {
        // OMI medio 1350 €/mq × 0,2 × destinazione PEEP 0,30 × abbattimento 1
        self::assertEqualsWithDelta(81.0, peepValoreMq(1350.0, 0.30, 1.0), self::DELTA);
    }

    public function testValoreMqArrotondatoA2Decimali(): void
    {
        // 1234,5 × 0,2 × 0,3 × 0,9 = 66,663 → 66,66
        self::assertSame(66.66, peepValoreMq(1234.5, 0.30, 0.9));
    }

    // ── Riscatto (c. 48) ────────────────────────────────────────────────

    public function testRiscattoEdificio1(): void
    {
        $r = peepRiscatto(81.0, 1360.0, 1000.0, 3314.15, 1.946);

        self::assertEqualsWithDelta(110160.0, $r['valore_area'], self::DELTA);
        self::assertEqualsWithDelta(110160.0, $r['quota_valore_area'], self::DELTA);
        self::assertEqualsWithDelta(1.71, $r['oneri_concessione_mq_euro'], self::DELTA);
        self::assertEqualsWithDelta(2327.80, $r['oneri_concessione_euro'], self::DELTA);
        // Solo visualizzazione: arrotondato
        self::assertEqualsWithDelta(3.33, $r['oneri_concessione_mq_rivalutato'], self::DELTA);
        // Correzione 3: nessun arrotondamento intermedio (legacy: 4528,80)
        self::assertEqualsWithDelta(4529.89, $r['oneri_concessione_quota'], self::DELTA);
        self::assertEqualsWithDelta(110160.0, $r['quota_riscatto_lorda'], self::DELTA);
        // 110160 × 0,75 × 0,60 − 4529,89 (legacy: 45043,20)
        self::assertEqualsWithDelta(45042.11, $r['riscatto_netto'], self::DELTA);
    }

    public function testMillesimiScalanoLeQuote(): void
    {
        $r = peepRiscatto(81.0, 1360.0, 500.0, 3314.15, 1.946);

        self::assertEqualsWithDelta(55080.0, $r['quota_riscatto_lorda'], self::DELTA);
        self::assertEqualsWithDelta(2264.95, $r['oneri_concessione_quota'], self::DELTA);
        self::assertEqualsWithDelta(55080.0 * 0.45 - 2264.95, $r['riscatto_netto'], self::DELTA);
    }

    public function testRiscattoNegativoVaAZero(): void
    {
        // Oneri rivalutati superiori al 45% del valore: niente da pagare
        $r = peepRiscatto(1.0, 100.0, 1000.0, 50000.0, 2.0);
        self::assertSame(0.0, $r['riscatto_netto']);
    }

    public function testCorrispettivoZeroNessunOnere(): void
    {
        // Comparto 21 ha corrispettivo 0: oneri 0, riscatto = 45% del valore
        $r = peepRiscatto(81.0, 1000.0, 1000.0, 0.0, 1.5);
        self::assertSame(0.0, $r['oneri_concessione_quota']);
        self::assertEqualsWithDelta(81000.0 * 0.45, $r['riscatto_netto'], self::DELTA);
    }

    // ── Affrancazione (c. 49-bis, DM 151/2020) ──────────────────────────

    public function testAffrancazioneEdificio1(): void
    {
        $a = peepAffrancazione(45042.11, self::roma('1994-12-06'), self::istanteRiferimento(), 99, true);

        self::assertSame(786668400, $a['data_convenzione']);
        self::assertSame(1796804835, $a['data_calcolo']);
        self::assertEqualsWithDelta(11691.0, $a['giorni_differenza'], self::DELTA);
        self::assertEqualsWithDelta(11691 / 365, $a['differenza_in_anni'], self::DELTA);
        self::assertSame(99, $a['durata_convenzione']);
        self::assertEqualsWithDelta(45042.11, $a['costo_riscatto'], self::DELTA);
        self::assertEqualsWithDelta(22521.055, $a['riscatto_abbattuto'], self::DELTA);
        self::assertEqualsWithDelta(0.676, $a['coefficiente_riduzione'], self::DELTA);
        // Correzione 1: CRVs = CRV × 0,5 (superficie, 60-99 anni)
        self::assertSame(0.5, $a['coefficiente_superficie']);
        // Legacy: 15.235,04 (senza CRVs, con riscatto non corretto)
        self::assertEqualsWithDelta(7617.33, $a['corrispettivo'], self::DELTA);
    }

    public function testCrvsNonSuperficieODurataFuoriRange(): void
    {
        $conv = self::roma('2000-01-01');
        $oggi = self::roma('2010-01-01');

        self::assertSame(1.0, peepAffrancazione(1000.0, $conv, $oggi, 99, false)['coefficiente_superficie']);
        self::assertSame(1.0, peepAffrancazione(1000.0, $conv, $oggi, 50, true)['coefficiente_superficie']);
        self::assertSame(1.0, peepAffrancazione(1000.0, $conv, $oggi, 100, true)['coefficiente_superficie']);
        self::assertSame(0.5, peepAffrancazione(1000.0, $conv, $oggi, 60, true)['coefficiente_superficie']);
    }

    public function testConvenzioneScadutaAffrancazioneZero(): void
    {
        // Correzione 2: ATC fermo alla durata (DM 151/2020) → mai negativa
        $a = peepAffrancazione(1000.0, self::roma('1950-01-01'), self::roma('2026-01-01'), 20, false);

        self::assertEqualsWithDelta(20.0, $a['differenza_in_anni'], self::DELTA);
        self::assertSame(0.0, $a['coefficiente_riduzione']);
        self::assertSame(0.0, $a['corrispettivo']);
    }

    public function testConvenzioneAnno0195(): void
    {
        // Comparto 15: data_convenzione 0195-03-04 (errore di inserimento)
        $a = peepAffrancazione(1000.0, self::roma('0195-03-04'), self::istanteRiferimento(), 99, true);
        self::assertSame(0.0, $a['corrispettivo']);
    }

    public function testDurataZeroNonDivide(): void
    {
        $a = peepAffrancazione(1000.0, self::roma('2000-01-01'), self::roma('2010-01-01'), 0, true);
        self::assertSame(0.0, $a['coefficiente_riduzione']);
        self::assertSame(0.0, $a['corrispettivo']);
    }

    public function testGiorniArrotondatiComeLegacy(): void
    {
        // Secondi arrotondati al giorno: alle 13:00 del 10° giorno → 11 giorni
        $a = peepAffrancazione(1000.0, self::roma('2020-01-01'), self::roma('2020-01-11 13:00'), 99, true);
        self::assertEqualsWithDelta(11.0, $a['giorni_differenza'], self::DELTA);
    }

    public function testAffrancazioneSenzaRiscattoZero(): void
    {
        $a = peepAffrancazione(0.0, self::roma('2000-01-01'), self::roma('2010-01-01'), 99, true);
        self::assertSame(0.0, $a['corrispettivo']);
    }
}
