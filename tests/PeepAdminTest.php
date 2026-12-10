<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PeepAdminTest extends TestCase
{
    // ── Soglie anomalie (come il legacy: totale per 50 millesimi) ────────

    public function testValoreControlloPer50Millesimi(): void
    {
        // Edificio di riferimento (fg 8 part 998): 45.042,11 + 7.617,33 per 1000 millesimi
        self::assertEqualsWithDelta(2632.97, peepValoreControllo(45.04211, 7.61733), 0.005);
    }

    public function testAffrancazioneNegativaIgnorata(): void
    {
        self::assertEqualsWithDelta(500.0, peepValoreControllo(10.0, -3.0), 1e-9);
    }

    public function testAnomaliaAiBordi(): void
    {
        self::assertSame('nullo', peepAnomalia(0.0));
        self::assertSame('nullo', peepAnomalia(-5.0));
        self::assertSame('sotto_soglia', peepAnomalia(999.99));
        self::assertNull(peepAnomalia(1000.0));
        self::assertNull(peepAnomalia(6000.0));
        self::assertSame('sopra_soglia', peepAnomalia(6000.01));
    }

    // ── CSV coefficienti ISTAT ──────────────────────────────────────────

    public function testCsvValidoConIntestazioneEVirgolaDecimale(): void
    {
        $esito = peepParseIstatCsv("\xEF\xBB\xBFanno;mese;coefficiente\r\n1993;12;2,025\r\n2026;10;1\r\n");

        self::assertSame([], $esito['errori']);
        self::assertSame([
            ['anno' => 1993, 'mese' => 12, 'indice' => 2.025],
            ['anno' => 2026, 'mese' => 10, 'indice' => 1.0],
        ], $esito['righe']);
    }

    public function testCsvSenzaIntestazioneConPuntoDecimale(): void
    {
        $esito = peepParseIstatCsv("2025;1;1.034567\n2026;10;1.000000\n\n");

        self::assertSame([], $esito['errori']);
        self::assertCount(2, $esito['righe']);
        self::assertSame(1.034567, $esito['righe'][0]['indice']);
    }

    /** @return array<string, array{string, string}> */
    public static function csvNonValidi(): array
    {
        return [
            'vuoto'             => ['', 'nessuna riga'],
            'mese 13'           => ["2026;13;1\n", 'riga 1'],
            'anno fuori range'  => ["1850;1;3\n2026;10;1\n", 'riga 1'],
            'indice zero'       => ["2026;9;0\n2026;10;1\n", 'riga 1'],
            'indice testo'      => ["2026;9;abc\n2026;10;1\n", 'riga 1'],
            'colonne mancanti'  => ["2026;10\n", 'riga 1'],
            'duplicato'         => ["2026;10;1\n2026;10;1\n", 'riga 2'],
            'senza riferimento' => ["2026;9;1,01\n2026;10;1,02\n", 'coefficiente 1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('csvNonValidi')]
    public function testCsvNonValidoNonProduceRighe(string $csv, string $nelMessaggio): void
    {
        $esito = peepParseIstatCsv($csv);

        self::assertSame([], $esito['righe']);
        self::assertNotEmpty($esito['errori']);
        self::assertStringContainsStringIgnoringCase($nelMessaggio, implode("\n", $esito['errori']));
    }

    // ── Validazione comparto ────────────────────────────────────────────

    /** @return array<string, string> */
    private static function compartoValido(): array
    {
        return [
            'descrizione' => 'PEEP n. 99', 'lotto' => 'A', 'ubicazione' => 'Via Prova',
            'costruttore' => 'Coop Prova', 'data_convenzione' => '1993-12-01', 'notaio' => '',
            'repertorio' => '', 'raccolta' => '', 'superficie' => '1200',
            'corrispettivo' => '5800,50', 'durata' => '99', 'riscatto' => '1',
        ];
    }

    public function testCompartoValido(): void
    {
        $esito = peepValidaComparto(self::compartoValido());

        self::assertSame([], $esito['errori']);
        self::assertSame('1993-12-01', $esito['dati']['data_convenzione']);
        self::assertSame(5800.5, $esito['dati']['corrispettivo']);
        self::assertSame(99, $esito['dati']['durata']);
        self::assertSame(1, $esito['dati']['riscatto']);
        self::assertSame(1200, $esito['dati']['superficie']);
    }

    public function testCompartoDataVuotaDiventaNull(): void
    {
        $esito = peepValidaComparto(['data_convenzione' => ''] + self::compartoValido());

        self::assertSame([], $esito['errori']);
        self::assertNull($esito['dati']['data_convenzione']);
    }

    /** @return array<string, array{string, string}> */
    public static function compartiNonValidi(): array
    {
        return [
            'descrizione vuota'     => ['descrizione', '  '],
            'data inesistente'      => ['data_convenzione', '1993-02-31'],
            'anno 0195'             => ['data_convenzione', '0195-03-04'],
            'data formato italiano' => ['data_convenzione', '01/12/1993'],
            'durata oltre 99'       => ['durata', '100'],
            'durata negativa'       => ['durata', '-1'],
            'corrispettivo testo'   => ['corrispettivo', 'abc'],
            'corrispettivo negat.'  => ['corrispettivo', '-1'],
            'riscatto 2'            => ['riscatto', '2'],
            'superficie decimale'   => ['superficie', '12,5'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('compartiNonValidi')]
    public function testCompartoNonValido(string $campo, string $valore): void
    {
        $esito = peepValidaComparto([$campo => $valore] + self::compartoValido());

        self::assertNotEmpty($esito['errori'], "$campo = '$valore' doveva essere rifiutato");
    }

    // ── Validazione edificio ────────────────────────────────────────────

    /** @return array<string, string> */
    private static function edificioValido(): array
    {
        return [
            'id_comparto' => '3', 'denominazione' => 'Edificio prova', 'foglio' => '8',
            'particella' => '998', 'superficie_area' => '1360', 'data_agibilita' => '',
            'protocollo' => '', 'titoli_edilizi' => '', 'flag_k_riscatto_forzato' => '1',
        ];
    }

    public function testEdificioValido(): void
    {
        $esito = peepValidaEdificio(self::edificioValido());

        self::assertSame([], $esito['errori']);
        self::assertSame(3, $esito['dati']['id_comparto']);
        self::assertSame(8, $esito['dati']['foglio']);
        self::assertSame(998, $esito['dati']['particella']);
        self::assertSame(1360, $esito['dati']['superficie_area']);
        self::assertNull($esito['dati']['data_agibilita']);
        self::assertSame(1, $esito['dati']['flag_k_riscatto_forzato']);
    }

    public function testEdificioFlagAssenteVale0(): void
    {
        $post = self::edificioValido();
        unset($post['flag_k_riscatto_forzato']);

        self::assertSame(0, peepValidaEdificio($post)['dati']['flag_k_riscatto_forzato']);
    }

    /** @return array<string, array{string, string}> */
    public static function edificiNonValidi(): array
    {
        return [
            'comparto mancante'  => ['id_comparto', ''],
            'foglio zero'        => ['foglio', '0'],
            'foglio testo'       => ['foglio', '8a'],
            'particella vuota'   => ['particella', ''],
            'superficie zero'    => ['superficie_area', '0'],
            'superficie decim.'  => ['superficie_area', '13,5'],
            'agibilità invalida' => ['data_agibilita', '2020-13-01'],
            'denominazione 51'   => ['denominazione', str_repeat('x', 51)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('edificiNonValidi')]
    public function testEdificioNonValido(string $campo, string $valore): void
    {
        $esito = peepValidaEdificio([$campo => $valore] + self::edificioValido());

        self::assertNotEmpty($esito['errori'], "$campo = '$valore' doveva essere rifiutato");
    }

    public function testValoriNonStringaNelPostRifiutati(): void
    {
        $esito = peepValidaEdificio(['foglio' => ['8']] + self::edificioValido());

        self::assertNotEmpty($esito['errori']);
    }

    // ── Parametri PEEP ──────────────────────────────────────────────────

    public function testParametriValidi(): void
    {
        $esito = peepValidaParametri(
            ['destinazione' => '111', 'abbattimento' => '0', 'diritti' => '120,50'],
            [5, 111],
            [1, 8]
        );

        self::assertSame([], $esito['errori']);
        self::assertSame(['PEEP_ID_DESTINAZIONE' => '111', 'PEEP_ID_ABBATTIMENTO' => '0', 'PEEP_IMPORTO_DIRITTI' => '120.5'], $esito['dati']);
    }

    /** @return array<string, array{string, string}> */
    public static function parametriNonValidi(): array
    {
        return [
            'destinazione inesistente' => ['destinazione', '999'],
            'abbattimento inesistente' => ['abbattimento', '99'],
            'diritti negativi'         => ['diritti', '-1'],
            'diritti testo'            => ['diritti', 'abc'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('parametriNonValidi')]
    public function testParametriNonValidi(string $campo, string $valore): void
    {
        $post = [$campo => $valore] + ['destinazione' => '111', 'abbattimento' => '8', 'diritti' => '120'];

        self::assertNotEmpty(peepValidaParametri($post, [111], [8])['errori']);
    }

    // ── Causa probabile delle anomalie ──────────────────────────────────

    /** @return array<string, mixed> calcolo dell'edificio 23 (PEEP n. 21), dati inventati coerenti */
    private static function calcoloOneriAlti(): array
    {
        return [
            'diritto_superficie' => 1, 'valore_area_mq' => 72.6, 'superficie_area' => 367,
            'riscatto_su_1000_millesimi' => [
                'quota_riscatto_lorda' => 26644.2, 'oneri_concessione_quota' => 22261.44,
                'oneri_concessione_mq_lire' => 58000.0,
            ],
        ];
    }

    public function testCausaOneriSuperioriAlValore(): void
    {
        $causa = peepCausaAnomalia('nullo', self::calcoloOneriAlti());

        self::assertStringContainsString('22.261,44', $causa);
        self::assertStringContainsString('11.989,89', $causa);
        self::assertStringContainsString('58.000', $causa);
    }

    public function testCausaComparto(): void
    {
        self::assertStringContainsString('comparto', peepCausaAnomalia('nullo', null));
    }

    public function testCausaOmiAssente(): void
    {
        self::assertStringContainsString('OMI', peepCausaAnomalia('nullo', ['valore_area_mq' => 0] + self::calcoloOneriAlti()));
    }

    public function testCausaSoglie(): void
    {
        self::assertStringContainsString('367 mq', peepCausaAnomalia('sotto_soglia', self::calcoloOneriAlti()));
        self::assertStringContainsString('72,60', peepCausaAnomalia('sopra_soglia', self::calcoloOneriAlti()));
    }

    // ── Fix revisione finale ────────────────────────────────────────────

    public function testMesiConvenzioneMancantiNelCsv(): void
    {
        $righe = [['anno' => 2020, 'mese' => 1, 'indice' => 1.2], ['anno' => 2026, 'mese' => 10, 'indice' => 1.0]];
        $comparti = [
            ['descrizione' => 'PEEP n. 19', 'data_convenzione' => '1994-12-06'],
            ['descrizione' => 'PEEP n. 5', 'data_convenzione' => '2020-01-15'],
            ['descrizione' => 'Senza data', 'data_convenzione' => null],
        ];

        self::assertSame(['PEEP n. 19 (12/1994)'], peepMesiConvenzioneMancanti($righe, $comparti));
    }

    public function testCompartoSuperficieECorrispettivoVuotiValgonoZero(): void
    {
        $esito = peepValidaComparto(['superficie' => '', 'corrispettivo' => ''] + self::compartoValido());

        self::assertSame([], $esito['errori']);
        self::assertSame(0, $esito['dati']['superficie']);
        self::assertSame(0.0, $esito['dati']['corrispettivo']);
    }

    public function testNumeriOltreIlLimiteDelDbRifiutati(): void
    {
        self::assertNotEmpty(peepValidaEdificio(['foglio' => '99999999999'] + self::edificioValido())['errori']);
        self::assertNotEmpty(peepValidaEdificio(['superficie_area' => '2147483648'] + self::edificioValido())['errori']);
        self::assertNotEmpty(peepValidaComparto(['superficie' => '99999999999999999999999'] + self::compartoValido())['errori']);
        self::assertNotEmpty(peepValidaComparto(['corrispettivo' => '1' . str_repeat('0', 20)] + self::compartoValido())['errori']);
        self::assertSame([], peepValidaEdificio(['foglio' => '2147483647'] + self::edificioValido())['errori']);
    }

    // ── Minori ──────────────────────────────────────────────────────────

    public function testCsvPrimaRigaConErroreNonPresaPerIntestazione(): void
    {
        $esito = peepParseIstatCsv("2O24;1;1,1\n2026;10;1\n");

        self::assertSame([], $esito['righe']);
        self::assertStringContainsStringIgnoringCase('riga 1', implode("\n", $esito['errori']));
    }

    public function testCsvCampiTraVirgolette(): void
    {
        $esito = peepParseIstatCsv("\"anno\";\"mese\";\"coefficiente\"\n\"2026\";\"10\";\"1,000000\"\n");

        self::assertSame([], $esito['errori']);
        self::assertSame([['anno' => 2026, 'mese' => 10, 'indice' => 1.0]], $esito['righe']);
    }

    public function testDirittiPiuDiDueDecimaliRifiutati(): void
    {
        self::assertNotEmpty(peepValidaParametri(['destinazione' => '111', 'abbattimento' => '0', 'diritti' => '12,345'], [111], [])['errori']);
        self::assertSame([], peepValidaParametri(['destinazione' => '111', 'abbattimento' => '0', 'diritti' => '12,34'], [111], [])['errori']);
    }

    public function testMessaggioNumeroTroppoGrande(): void
    {
        $errori = peepValidaEdificio(['foglio' => '99999999999'] + self::edificioValido())['errori'];

        self::assertStringContainsString('2147483647', implode(' ', $errori));
    }

    public function testParametroInteroQueryString(): void
    {
        self::assertSame(8, peepInteroPositivo('08'));
        self::assertSame(998, peepInteroPositivo('998'));
        self::assertNull(peepInteroPositivo('0'));
        self::assertNull(peepInteroPositivo('-1'));
        self::assertNull(peepInteroPositivo('8a'));
        self::assertNull(peepInteroPositivo(['8']));
        self::assertNull(peepInteroPositivo(null));
        self::assertNull(peepInteroPositivo('99999999999'));
    }

    // ── Aggiunta di un mese ISTAT dal form ─────────────────────────────

    /**
     * @param array<string, string> $sovrascrivi
     * @return array<string, string>
     */
    private static function nuovoMese(array $sovrascrivi = []): array
    {
        return $sovrascrivi + ['anno' => '2026', 'mese' => '11', 'foi_nuovo' => '121,4', 'foi_attuale' => '121,1'];
    }

    public function testNuovoMeseValido(): void
    {
        $esito = peepValidaNuovoMeseIstat(self::nuovoMese(), ['anno' => 2026, 'mese' => 10]);

        self::assertSame([], $esito['errori']);
        self::assertNotNull($esito['dati']);
        self::assertSame(2026, $esito['dati']['anno']);
        self::assertSame(11, $esito['dati']['mese']);
        self::assertSame(121.4, $esito['dati']['foi_nuovo']);
        self::assertSame(121.1, $esito['dati']['foi_attuale']);
        self::assertEqualsWithDelta(121.4 / 121.1, $esito['dati']['fattore'], 1e-12);
    }

    public function testNuovoMeseDopoDicembre(): void
    {
        $esito = peepValidaNuovoMeseIstat(self::nuovoMese(['anno' => '2027', 'mese' => '1']), ['anno' => 2026, 'mese' => 12]);

        self::assertSame([], $esito['errori']);
    }

    public function testNuovoMeseNonSuccessivoRifiutato(): void
    {
        foreach ([['2026', '10'], ['2026', '9'], ['2025', '12']] as [$anno, $mese]) {
            $esito = peepValidaNuovoMeseIstat(self::nuovoMese(['anno' => $anno, 'mese' => $mese]), ['anno' => 2026, 'mese' => 10]);
            self::assertNull($esito['dati'], "$mese/$anno");
            self::assertStringContainsString('10/2026', implode(' ', $esito['errori']));
        }
    }

    public function testNuovoMeseSenzaRiferimentoRifiutato(): void
    {
        $esito = peepValidaNuovoMeseIstat(self::nuovoMese(), null);

        self::assertNull($esito['dati']);
        self::assertNotEmpty($esito['errori']);
    }

    public function testNuovoMeseInputNonValidi(): void
    {
        $rif = ['anno' => 2026, 'mese' => 10];
        foreach ([
            ['mese' => '13'], ['mese' => '0'], ['mese' => 'x'], ['anno' => '1800'],
            ['foi_nuovo' => '0'], ['foi_nuovo' => '-1'], ['foi_nuovo' => ''], ['foi_attuale' => 'abc'],
            ['foi_nuovo' => '200', 'foi_attuale' => '100'], // variazione +100%: valori sbagliati
        ] as $campi) {
            $esito = peepValidaNuovoMeseIstat(self::nuovoMese($campi), $rif);
            self::assertNull($esito['dati'], json_encode($campi) ?: '');
            self::assertNotEmpty($esito['errori'], json_encode($campi) ?: '');
        }
    }

    public function testRicalcoloIstatMoltiplicaEAggiungeIlMese(): void
    {
        $righe = [
            ['anno' => 1994, 'mese' => 12, 'indice' => 1.946],
            ['anno' => 2026, 'mese' => 9, 'indice' => 1.002],
            ['anno' => 2026, 'mese' => 10, 'indice' => 1.0],
        ];

        $nuove = peepRicalcolaIstat($righe, 2026, 11, 1.01);

        self::assertSame([
            ['anno' => 1994, 'mese' => 12, 'indice' => 1.96546],
            ['anno' => 2026, 'mese' => 9, 'indice' => 1.01202],
            ['anno' => 2026, 'mese' => 10, 'indice' => 1.01],
            ['anno' => 2026, 'mese' => 11, 'indice' => 1.0],
        ], $nuove);
    }

    public function testRicalcoloIstatArrotondaASeiDecimali(): void
    {
        $nuove = peepRicalcolaIstat([['anno' => 2026, 'mese' => 10, 'indice' => 1.0]], 2026, 11, 121.4 / 121.1);

        self::assertSame(1.002477, $nuove[0]['indice']);
        self::assertSame(['anno' => 2026, 'mese' => 11, 'indice' => 1.0], $nuove[1]);
    }

    // ── Lunghezza dei testi senza mbstring (assente da php:8.6-apache) ──

    public function testLunghezzaInCaratteri(): void
    {
        self::assertSame(7, peepLunghezza('Società'));
        self::assertSame(0, peepLunghezza(''));
        self::assertSame(3, peepLunghezza('€€€'));
        self::assertNull(peepLunghezza("Societ\xE0")); // latin1: non UTF-8
    }

    public function testTestoNonUtf8RifiutatoSenzaEccezione(): void
    {
        $errori = peepValidaComparto(['costruttore' => "HABITAT Societ\xE0"] + self::compartoValido())['errori'];

        self::assertStringContainsString('costruttore', implode(' ', $errori));
    }

    public function testTestoAccentatoAlLimite(): void
    {
        // 250 caratteri accentati = 500 byte: ammessi, il limite è in caratteri
        self::assertSame([], peepValidaComparto(['costruttore' => str_repeat('à', 250)] + self::compartoValido())['errori']);
        self::assertNotSame([], peepValidaComparto(['costruttore' => str_repeat('à', 251)] + self::compartoValido())['errori']);
    }

    // ── Zona PRG (destinazione urbanistica) del comparto ─────────────────

    public function testCompartoSenzaZonaValeNull(): void
    {
        $esito = peepValidaComparto(['id_destinazione' => ''] + self::compartoValido(), [107, 111]);

        self::assertSame([], $esito['errori']);
        self::assertNull($esito['dati']['id_destinazione']);
    }

    public function testCompartoConZonaEsistente(): void
    {
        $esito = peepValidaComparto(['id_destinazione' => '107'] + self::compartoValido(), [107, 111]);

        self::assertSame([], $esito['errori']);
        self::assertSame(107, $esito['dati']['id_destinazione']);
    }

    public function testCompartoConZonaInesistenteRifiutato(): void
    {
        $esito = peepValidaComparto(['id_destinazione' => '999'] + self::compartoValido(), [107, 111]);

        self::assertNotSame([], $esito['errori']);
        self::assertNull($esito['dati']['id_destinazione']);
        self::assertNotSame([], peepValidaComparto(['id_destinazione' => 'C2'] + self::compartoValido(), [107])['errori']);
    }

    public function testCompartiSenzaZona(): void
    {
        $comparti = [
            ['descrizione' => 'PEEP n. 1', 'id_destinazione' => null],
            ['descrizione' => 'PEEP n. 2', 'id_destinazione' => '107'],
            ['descrizione' => 'PEEP n. 3', 'id_destinazione' => '999'],
        ];

        self::assertSame(
            ['PEEP n. 1 (zona PRG da indicare)', 'PEEP n. 3 (zona PRG inesistente)'],
            peepCompartiSenzaZona($comparti, [107, 111])
        );
    }

    // ── Controlli sui dati dei comparti ──────────────────────────────────

    public function testCompartoCorrispettivoFuoriIntervallo(): void
    {
        $comparti = [
            ['descrizione' => 'Ok', 'riscatto' => 1, 'corrispettivo' => '3314.15', 'superficie' => '30753', 'superficie_edifici' => '2745'],
            ['descrizione' => 'Basso', 'riscatto' => 1, 'corrispettivo' => '7.05', 'superficie' => '9000', 'superficie_edifici' => '1825'],
            ['descrizione' => 'Zero', 'riscatto' => 1, 'corrispettivo' => '0.00', 'superficie' => '1934', 'superficie_edifici' => '210'],
            ['descrizione' => 'Alto', 'riscatto' => 1, 'corrispettivo' => '58000', 'superficie' => '2940', 'superficie_edifici' => '367'],
            ['descrizione' => 'Proprieta', 'riscatto' => 0, 'corrispettivo' => '0', 'superficie' => '100', 'superficie_edifici' => '100'],
        ];

        self::assertSame([
            "Basso: corrispettivo 7,05 lire/mq fuori dall'intervallo plausibile (500-30.000)",
            "Zero: corrispettivo 0,00 lire/mq fuori dall'intervallo plausibile (500-30.000)",
            "Alto: corrispettivo 58.000,00 lire/mq fuori dall'intervallo plausibile (500-30.000)",
        ], peepAnomalieComparti($comparti));
    }

    public function testCompartoSuperficieMinoreDegliEdifici(): void
    {
        $comparti = [
            ['descrizione' => 'Piccolo', 'riscatto' => 1, 'corrispettivo' => '9492.03', 'superficie' => '30', 'superficie_edifici' => '1400'],
            ['descrizione' => 'Vuoto', 'riscatto' => 1, 'corrispettivo' => '3007', 'superficie' => '0', 'superficie_edifici' => '2607'],
            ['descrizione' => 'SenzaEdifici', 'riscatto' => 1, 'corrispettivo' => '3007', 'superficie' => '0', 'superficie_edifici' => null],
        ];

        self::assertSame([
            'Piccolo: superficie del comparto (30 mq) minore delle aree dei suoi edifici (1.400 mq)',
            'Vuoto: superficie del comparto (0 mq) minore delle aree dei suoi edifici (2.607 mq)',
        ], peepAnomalieComparti($comparti));
    }
}
