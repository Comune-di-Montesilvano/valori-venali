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

    // ── JSON della risposta ─────────────────────────────────────────────

    public function testJsonConTestoNonUtf8NonSiSvuota(): void
    {
        // Dati importati da latin1: json_encode() darebbe false → 200 vuoto
        $json = peepJson([['denominazione' => "CONDOMINIO \xE8", 'k_riscatto' => 1.5]]);

        $dati = json_decode($json, true);
        self::assertIsArray($dati);
        self::assertSame(1.5, $dati[0]['k_riscatto']);
        self::assertStringStartsWith('CONDOMINIO ', $dati[0]['denominazione']);
    }

    public function testJsonSlashNonEscapati(): void
    {
        self::assertSame('{"periodo":"Semestre 2026/1"}', peepJson(['periodo' => 'Semestre 2026/1']));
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
        // Vetustà trentennale: 32 anni trascorsi, ma oltre 30 conta sempre 30 → (99 − 30) / 99
        self::assertEqualsWithDelta(0.697, $a['coefficiente_riduzione'], self::DELTA);
        // CRVs (DM 151/2020 art. 1 c. 3) non si applica più: ufficio, 10/12/2026
        self::assertSame(1.0, $a['coefficiente_superficie']);
        // 45042,11 × 0,5 × 69/99 (legacy: 15.235,04 con ATC reale e riscatto non corretto)
        self::assertSame(15696.49, $a['corrispettivo']);
    }

    public function testNessunCrvs(): void
    {
        $conv = self::roma('2000-01-01');
        $oggi = self::roma('2010-01-01');

        foreach ([[99, false], [50, true], [100, true], [60, true], [99, true]] as [$durata, $superficie]) {
            self::assertSame(1.0, peepAffrancazione(1000.0, $conv, $oggi, $durata, $superficie)['coefficiente_superficie']);
        }
    }

    public function testVetustaTrentennale(): void
    {
        // Fino a 30 anni conta l'età reale: 10 anni → (99 − 10) / 99
        $dieci = peepAffrancazione(1000.0, self::roma('2000-01-01'), self::roma('2010-01-01'), 99, true);
        self::assertSame(arrotondaImporto(1000.0 * 0.5 * (99 - 3653 / 365) / 99), $dieci['corrispettivo']);

        // Da 30 anni in poi sempre 30: 76 anni → 69/99, non (99 − 76)/99
        $vecchia = peepAffrancazione(1000.0, self::roma('1950-01-01'), self::roma('2026-01-01'), 99, true);
        self::assertSame(arrotondaImporto(1000.0 * 0.5 * 69 / 99), $vecchia['corrispettivo']);
        self::assertSame(0.697, $vecchia['coefficiente_riduzione']);

        // Solo per le convenzioni in diritto di superficie di 99 anni
        $proprieta = peepAffrancazione(1000.0, self::roma('1950-01-01'), self::roma('2026-01-01'), 99, false);
        self::assertSame(arrotondaImporto(1000.0 * 0.5 * (99 - 27759 / 365) / 99), $proprieta['corrispettivo']);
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

    // ── Risposta action=calcolo (contratto API legacy) ─────────────────

    /** @return array<string, mixed> */
    private static function edificio1(): array
    {
        // Come arriva da PDO (int nativi, DECIMAL come stringa)
        return [
            'id_edificio' => 1, 'id_comparto' => 1, 'denominazione' => 'EDIFICIO DI PROVA',
            'foglio' => 8, 'particella' => 998, 'superficie_area' => 1360,
            'data_agibilita' => '1999-05-12', 'protocollo' => '1', 'titoli_edilizi' => '',
            'flag_k_riscatto_forzato' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private static function comparto1(int $riscatto = 1): array
    {
        return [
            'id_comparto' => 1, 'data_convenzione' => '1994-12-06',
            'corrispettivo' => '3314.15', 'durata' => 99, 'riscatto' => $riscatto,
        ];
    }

    /** @return array{periodo: string, valore_base_omi: float, coefficiente_destinazione: float, coefficiente_abbattimento: float} */
    private static function omi1(): array
    {
        return [
            'periodo' => 'Semestre 2026/1', 'valore_base_omi' => 1350.0,
            'coefficiente_destinazione' => 0.30, 'coefficiente_abbattimento' => 1.0,
        ];
    }

    /** @return array<string, mixed> */
    private static function risposta1(): array
    {
        return peepRispostaCalcolo(self::edificio1(), self::comparto1(), self::omi1(), 1.946, 120.0, self::istanteRiferimento());
    }

    public function testChiaviContrattoLegacy(): void
    {
        $r = self::risposta1();

        self::assertSame([
            'edificio', 'riscatto_su_1000_millesimi', 'affrancazione_su_1000_millesimi', 'diritto_superficie',
            'k_riscatto', 'k_affrancazione', 'omi_semestre', 'superficie_area', 'valore_area_mq', 'valore_area',
            'quota_riscatto_lorda_base', 'oneri_mq', 'quota_oneri_base', 'mese_rivalutazione', 'indice_istat',
            'data_convenzione', 'giorni_differenza', 'differenza_anni', 'durata_convenzione',
            'riduzione_anni_residui', 'importo_diritti', 'forced',
        ], array_keys($r));

        self::assertIsArray($r['riscatto_su_1000_millesimi']);
        self::assertSame([
            'periodo_omi', 'superficie', 'valore_base_omi', 'coefficiente_destinazione', 'coefficiente_abbattimento',
            'moltiplicatore_abbattimento', 'moltiplicatore_riduzione', 'valore_mq', 'riscatto_mq', 'valore_area',
            'millesimi', 'quota_valore_area', 'oneri_concessione_mq_lire', 'oneri_concessione_mq_euro',
            'oneri_concessione_euro', 'indice_istat', 'mese_rivalutazione', 'oneri_concessione_mq_rivalutato',
            'oneri_concessione_rivalutato', 'oneri_concessione_quota', 'quota_riscatto_lorda', 'riscatto_netto',
        ], array_keys($r['riscatto_su_1000_millesimi']));

        self::assertIsArray($r['affrancazione_su_1000_millesimi']);
        self::assertSame([
            'data_convenzione', 'data_calcolo', 'giorni_differenza', 'differenza_in_anni', 'durata_convenzione',
            'costo_riscatto', 'riscatto_abbattuto', 'coefficiente_riduzione', 'coefficiente_superficie', 'corrispettivo',
        ], array_keys($r['affrancazione_su_1000_millesimi']));

        self::assertSame(self::edificio1(), $r['edificio']);
    }

    public function testValoriEdificio1(): void
    {
        $r = self::risposta1();

        self::assertEqualsWithDelta(45.04211, $r['k_riscatto'], self::DELTA);
        self::assertEqualsWithDelta(15.69649, $r['k_affrancazione'], self::DELTA); // 45042,11 × 0,5 × 69/99
        self::assertSame('Semestre 2026/1', $r['omi_semestre']);
        self::assertEqualsWithDelta(1360.0, $r['superficie_area'], self::DELTA);
        self::assertEqualsWithDelta(81.0, $r['valore_area_mq'], self::DELTA);
        self::assertEqualsWithDelta(110160.0, $r['valore_area'], self::DELTA);
        self::assertEqualsWithDelta(110.16, $r['quota_riscatto_lorda_base'], self::DELTA);
        self::assertEqualsWithDelta(3.33, $r['oneri_mq'], self::DELTA);
        self::assertEqualsWithDelta(4.52989, $r['quota_oneri_base'], self::DELTA);
        self::assertSame('12/1994', $r['mese_rivalutazione']);
        self::assertEqualsWithDelta(1.946, $r['indice_istat'], self::DELTA);
        self::assertSame('06-12-1994', $r['data_convenzione']);
        self::assertEqualsWithDelta(11691.0, $r['giorni_differenza'], self::DELTA);
        self::assertSame(99, $r['durata_convenzione']);
        self::assertEqualsWithDelta(0.697, $r['riduzione_anni_residui'], self::DELTA);
        self::assertSame(120.0, $r['importo_diritti']);
        self::assertSame(1, $r['diritto_superficie']);
        self::assertSame(0, $r['forced']);

        $risc = $r['riscatto_su_1000_millesimi'];
        self::assertIsArray($risc);
        self::assertEqualsWithDelta(36.45, $risc['riscatto_mq'], self::DELTA);
        self::assertSame(1.0, $risc['moltiplicatore_abbattimento']);
        self::assertSame(1.0, $risc['moltiplicatore_riduzione']);
        self::assertEqualsWithDelta(1000.0, $risc['millesimi'], self::DELTA);
        self::assertEqualsWithDelta(3314.15, $risc['oneri_concessione_mq_lire'], self::DELTA);
    }

    public function testIstatAssente(): void
    {
        $r = peepRispostaCalcolo(self::edificio1(), self::comparto1(), self::omi1(), null, 120.0, self::istanteRiferimento());

        self::assertEqualsWithDelta(1.0, $r['indice_istat'], self::DELTA);
        self::assertSame('', $r['mese_rivalutazione']);
        // Oneri non rivalutati: 3314,15 / 1936,27 × 1360
        self::assertEqualsWithDelta(110.16 - round(3314.15 / 1936.27 * 1360, 2) / 1000, $r['quota_riscatto_lorda_base'] - $r['quota_oneri_base'], self::DELTA);
    }

    public function testOmiAssente(): void
    {
        // Foglio non mappato o zona senza valori OMI: calcolo a zero, non errore
        $r = peepRispostaCalcolo(self::edificio1(), self::comparto1(), null, 1.946, 120.0, self::istanteRiferimento());

        self::assertSame('', $r['omi_semestre']);
        self::assertEqualsWithDelta(0.0, $r['valore_area_mq'], self::DELTA);
        self::assertSame(0.0, $r['k_riscatto']);
        self::assertSame(0.0, $r['k_affrancazione']);
    }

    public function testCompartoInProprietaNoRiscatto(): void
    {
        // Correzione 4: comparto già in proprietà → niente riscatto, solo affrancazione
        $r = peepRispostaCalcolo(self::edificio1(), self::comparto1(0), self::omi1(), 1.946, 120.0, self::istanteRiferimento());

        self::assertSame(0, $r['diritto_superficie']);
        self::assertSame(0.0, $r['k_riscatto']);
        // Senza CRVs: 45042,11 × 0,5 × (99 − ATC)/99
        self::assertEqualsWithDelta(round(45042.11 * 0.5 * (99 - 11691 / 365) / 99, 2) / 1000, $r['k_affrancazione'], self::DELTA);
    }

    public function testKMaiNegativi(): void
    {
        $comparto = self::comparto1();
        $comparto['corrispettivo'] = '999999';
        $r = peepRispostaCalcolo(self::edificio1(), $comparto, self::omi1(), 1.946, 120.0, self::istanteRiferimento());

        self::assertSame(0.0, $r['k_riscatto']);
        self::assertSame(0.0, $r['k_affrancazione']);
    }

    public function testDataConvenzioneNonValida(): void
    {
        $comparto = self::comparto1();
        $comparto['data_convenzione'] = '0000-00-00';
        $r = peepRispostaCalcolo(self::edificio1(), $comparto, self::omi1(), null, 120.0, self::istanteRiferimento());

        self::assertNull($r['data_convenzione']);
        self::assertSame(0.0, $r['k_affrancazione']);
    }

    // ── Minori: output senza rumore di virgola mobile, data non valida ──

    public function testOutputSenzaRumoreVirgolaMobile(): void
    {
        // 72,60 €/mq × 367 mq = 26644,199999999997 in double
        $edificio = ['superficie_area' => 367] + self::edificio1();
        $omi = ['valore_base_omi' => 1210.0] + self::omi1(); // 1210 × 0,2 × 0,30 = 72,60
        $r = peepRispostaCalcolo($edificio, self::comparto1(), $omi, 1.946, 120.0, self::istanteRiferimento());

        self::assertSame(26644.2, $r['valore_area']);
        self::assertSame(26644.2, $r['riscatto_su_1000_millesimi']['valore_area']);
        foreach (['k_riscatto', 'k_affrancazione'] as $k) {
            self::assertSame(round($r[$k], 5), $r[$k], "$k con più di 5 decimali");
        }
    }

    public function testDataNonValidaNessunaRiduzione(): void
    {
        $comparto = ['data_convenzione' => '0000-00-00'] + self::comparto1();
        $r = peepRispostaCalcolo(self::edificio1(), $comparto, self::omi1(), null, 120.0, self::istanteRiferimento());

        self::assertSame(0.0, $r['riduzione_anni_residui']);
    }
}
