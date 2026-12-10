<?php
/**
 * Formula PEEP — funzioni pure, senza DB né richiesta HTTP
 * (testate in tests/PeepTest.php).
 *
 * Corrispettivo per la trasformazione del diritto di superficie in proprietà
 * (L. 448/1998 art. 31 c. 48):
 *   Cc.48 = valore area × quota millesimale × 0,75 × 0,60 − oneri di concessione
 *           rivalutati ISTAT (dal mese della convenzione all'ultimo indice)
 *
 * Corrispettivo per la rimozione dei vincoli (c. 49-bis, DM MEF 151/2020 art. 1):
 *   CRV  = Cc.48 × 0,5 × (ADC − ATC) / ADC        ATC limitato a [0, ADC]
 *   Convenzioni in diritto di superficie di 99 anni: ATC al massimo 30
 *   (vetustà trentennale, art. 6 del modello di convenzione regionale), quindi
 *   il coefficiente non scende sotto 69/99.
 *   Il CRVs (× 0,5, DM 151/2020 art. 1 c. 3) non si applica: superato dalle
 *   modifiche all'art. 31 del DL 21/2022 (L. 51/2022). Conferma dell'ufficio
 *   del 10/12/2026.
 *
 * Il valore dell'area al mq viene dalla formula del valore venale
 * (calcolo.php, calcolaValoreVenale): mai duplicarla qui.
 *
 * Correzioni rispetto al software legacy (spec 2026-12-09-modulo-peep-design.md):
 * ATC limitato alla durata e vetustà trentennale, nessun arrotondamento
 * intermedio degli oneri.
 */

/** Cambio lire/euro: gli oneri delle convenzioni storiche sono in lire/mq */
const PEEP_LIRE_PER_EURO = 1936.27;
/**
 * Riduzione del 25% dell'art. 37 c. 1, secondo periodo, DPR 327/2001
 * (espropri per "interventi di riforma economico-sociale"): Cc.48 = 60% ×
 * (75% × valore venale). Confermata dall'ufficio il 10/12/2026.
 */
const PEEP_PERCENTUALE_VALORE_VENALE = 0.75;
/** 60% del valore: L. 448/1998 art. 31 c. 48 */
const PEEP_ABBATTIMENTO_VALORE = 0.60;
/** 50% del corrispettivo c. 48: DM MEF 151/2020 art. 1 c. 1-2 */
const PEEP_QUOTA_AFFRANCAZIONE = 0.5;
/** Vetustà trentennale: oltre 30 anni dalla convenzione conta sempre 30 (convenzioni di 99 anni) */
const PEEP_VETUSTA_MAX_ANNI = 30;
const PEEP_DURATA_VETUSTA = 99;

/**
 * Valore dell'area al mq: valore venale unitario (VMR × destinazione ×
 * abbattimento, senza oneri di adattamento), arrotondato ai centesimi.
 */
function peepValoreMq(float $valoreOmi, float $coeffDestinazione, float $coeffAbbattimento): float
{
    $calcolo = calcolaValoreVenale($valoreOmi, $coeffDestinazione, $coeffAbbattimento, 1.0, false);

    return arrotondaImporto($calcolo['valore_unitario'], 2);
}

/**
 * Corrispettivo di trasformazione (c. 48) per una quota millesimale.
 *
 * @return array{valore_area: float, quota_valore_area: float, oneri_concessione_mq_euro: float, oneri_concessione_euro: float, oneri_concessione_mq_rivalutato: float, oneri_concessione_rivalutato: float, oneri_concessione_quota: float, quota_riscatto_lorda: float, riscatto_netto: float}
 */
function peepRiscatto(
    float $valoreMq,
    float $superficie,
    float $millesimi,
    float $corrispettivoLireMq,
    float $indiceIstat
): array {
    $quota = $millesimi / 1000;
    $valoreArea = $valoreMq * $superficie;
    $oneriMqRivalutati = $corrispettivoLireMq * $indiceIstat / PEEP_LIRE_PER_EURO;
    $oneriRivalutati = $oneriMqRivalutati * $superficie;
    $oneriQuota = arrotondaImporto($oneriRivalutati * $quota, 2);
    $quotaLorda = arrotondaImporto($valoreArea * $quota, 2);
    $netto = $quotaLorda * PEEP_PERCENTUALE_VALORE_VENALE * PEEP_ABBATTIMENTO_VALORE - $oneriQuota;

    return [
        'valore_area'                     => $valoreArea,
        'quota_valore_area'               => arrotondaImporto($valoreArea * $quota, 2),
        'oneri_concessione_mq_euro'       => arrotondaImporto($corrispettivoLireMq / PEEP_LIRE_PER_EURO, 2),
        'oneri_concessione_euro'          => arrotondaImporto($corrispettivoLireMq * $superficie / PEEP_LIRE_PER_EURO, 2),
        'oneri_concessione_mq_rivalutato' => arrotondaImporto($oneriMqRivalutati, 2),
        'oneri_concessione_rivalutato'    => $oneriRivalutati,
        'oneri_concessione_quota'         => $oneriQuota,
        'quota_riscatto_lorda'            => $quotaLorda,
        'riscatto_netto'                  => max(0.0, arrotondaImporto($netto, 2)),
    ];
}

/**
 * Corrispettivo di rimozione dei vincoli (DM MEF 151/2020) sul corrispettivo
 * c. 48 già riferito alla quota millesimale.
 *
 * ATC = anni (con frazione) trascorsi: giorni arrotondati come il legacy
 * (secondi / 86400), divisi per 365, limitati a [0, durata].
 *
 * @return array{data_convenzione: int, data_calcolo: int, giorni_differenza: float, differenza_in_anni: float, durata_convenzione: int, costo_riscatto: float, riscatto_abbattuto: float, coefficiente_riduzione: float, coefficiente_superficie: float, corrispettivo: float}
 */
function peepAffrancazione(
    float $riscattoNetto,
    DateTimeImmutable $dataConvenzione,
    DateTimeImmutable $dataCalcolo,
    int $durata,
    bool $dirittoSuperficie
): array {
    $tsConvenzione = $dataConvenzione->getTimestamp();
    $tsCalcolo = $dataCalcolo->getTimestamp();
    $giorni = round(($tsCalcolo - $tsConvenzione) / 86400);
    $atc = min(max($giorni / 365, 0.0), max($durata, 0));
    // convenzione scaduta: nessun vincolo da rimuovere (resta 0 anche con la vetustà)
    $atcVetusta = $dirittoSuperficie && $durata === PEEP_DURATA_VETUSTA && $atc < $durata
        ? min($atc, PEEP_VETUSTA_MAX_ANNI)
        : $atc;

    // CRVs non più applicato: chiave mantenuta a 1 per il contratto dell'API
    $coeffSuperficie = 1.0;

    $riduzione = $durata > 0 ? ($durata - $atcVetusta) / $durata : 0.0;
    $corrispettivo = $riscattoNetto * PEEP_QUOTA_AFFRANCAZIONE * $riduzione;

    return [
        'data_convenzione'        => $tsConvenzione,
        'data_calcolo'            => $tsCalcolo,
        'giorni_differenza'       => $giorni,
        'differenza_in_anni'      => (float) $atc,
        'durata_convenzione'      => $durata,
        'costo_riscatto'          => $riscattoNetto,
        'riscatto_abbattuto'      => $riscattoNetto * PEEP_QUOTA_AFFRANCAZIONE,
        'coefficiente_riduzione'  => arrotondaImporto($riduzione, 3),
        'coefficiente_superficie' => $coeffSuperficie,
        'corrispettivo'           => max(0.0, arrotondaImporto($corrispettivo, 2)),
    ];
}

/**
 * Data della convenzione (colonna DATE) nel fuso del Comune. null se assente
 * o non valida (es. 0000-00-00): in quel caso niente rivalutazione ISTAT e
 * niente affrancazione.
 */
function peepDataConvenzione(mixed $valore): ?DateTimeImmutable
{
    if (!is_string($valore) || $valore === '') {
        return null;
    }
    $data = DateTimeImmutable::createFromFormat('!Y-m-d', $valore, new DateTimeZone('Europe/Rome'));
    if ($data === false || DateTimeImmutable::getLastErrors() !== false) {
        return null;
    }

    return $data;
}

/**
 * Risposta di api_peep.php?action=calcolo per un edificio, su 1000 millesimi:
 * stesse chiavi dell'API legacy (servizi…/api/peep.php), usate dal simulatore
 * form.io del sito (k_riscatto, k_affrancazione × millesimi del subalterno).
 *
 * @param array<string, mixed> $edificio riga peep_edifici
 * @param array<string, mixed> $comparto riga peep_comparti
 * @param array{periodo: string, valore_base_omi: float, coefficiente_destinazione: float, coefficiente_abbattimento: float}|null $omi
 *        null se il foglio non ha zona OMI o la zona non ha valori
 * @param float|null $indiceIstat coefficiente di rivalutazione del mese della convenzione
 * @return array<string, mixed>
 */
function peepRispostaCalcolo(
    array $edificio,
    array $comparto,
    ?array $omi,
    ?float $indiceIstat,
    float $importoDiritti,
    DateTimeImmutable $dataCalcolo
): array {
    $millesimi = 1000.0;
    $superficie = (float) $edificio['superficie_area'];
    $corrispettivoLire = (float) $comparto['corrispettivo'];
    $durata = (int) $comparto['durata'];
    $dirittoSuperficie = (int) $comparto['riscatto'] === 1;
    $dataConvenzione = peepDataConvenzione($comparto['data_convenzione'] ?? null);

    $valoreMq = $omi === null
        ? 0.0
        : peepValoreMq($omi['valore_base_omi'], $omi['coefficiente_destinazione'], $omi['coefficiente_abbattimento']);

    $istat = ($dataConvenzione !== null && $indiceIstat !== null) ? $indiceIstat : 1.0;
    $meseRivalutazione = ($dataConvenzione !== null && $indiceIstat !== null) ? $dataConvenzione->format('m/Y') : '';

    $riscatto = peepRiscatto($valoreMq, $superficie, $millesimi, $corrispettivoLire, $istat);
    $affrancazione = $dataConvenzione !== null
        ? peepAffrancazione($riscatto['riscatto_netto'], $dataConvenzione, $dataCalcolo, $durata, $dirittoSuperficie)
        : array_replace(
            peepAffrancazione(0.0, $dataCalcolo, $dataCalcolo, $durata, $dirittoSuperficie),
            // senza data non si sa quanti anni restano: nessuna riduzione, nessun corrispettivo
            ['data_convenzione' => 0, 'costo_riscatto' => $riscatto['riscatto_netto'], 'coefficiente_riduzione' => 0.0]
        );

    $dettaglioRiscatto = [
        'periodo_omi'                     => $omi['periodo'] ?? '',
        'superficie'                      => $superficie,
        'valore_base_omi'                 => $omi['valore_base_omi'] ?? 0.0,
        'coefficiente_destinazione'       => $omi['coefficiente_destinazione'] ?? 1.0,
        'coefficiente_abbattimento'       => $omi['coefficiente_abbattimento'] ?? 1.0,
        'moltiplicatore_abbattimento'     => 1.0,
        'moltiplicatore_riduzione'        => 1.0,
        'valore_mq'                       => $valoreMq,
        'riscatto_mq'                     => arrotondaImporto($valoreMq * PEEP_ABBATTIMENTO_VALORE * PEEP_PERCENTUALE_VALORE_VENALE, 2),
        'valore_area'                     => arrotondaImporto($riscatto['valore_area']),
        'millesimi'                       => $millesimi,
        'quota_valore_area'               => $riscatto['quota_valore_area'],
        'oneri_concessione_mq_lire'       => $corrispettivoLire,
        'oneri_concessione_mq_euro'       => $riscatto['oneri_concessione_mq_euro'],
        'oneri_concessione_euro'          => $riscatto['oneri_concessione_euro'],
        'indice_istat'                    => $istat,
        'mese_rivalutazione'              => $meseRivalutazione,
        'oneri_concessione_mq_rivalutato' => $riscatto['oneri_concessione_mq_rivalutato'],
        'oneri_concessione_rivalutato'    => $riscatto['oneri_concessione_rivalutato'],
        'oneri_concessione_quota'         => $riscatto['oneri_concessione_quota'],
        'quota_riscatto_lorda'            => $riscatto['quota_riscatto_lorda'],
        'riscatto_netto'                  => $riscatto['riscatto_netto'],
    ];

    return [
        'edificio'                        => $edificio,
        'riscatto_su_1000_millesimi'      => $dettaglioRiscatto,
        'affrancazione_su_1000_millesimi' => $affrancazione,
        'diritto_superficie'              => $dirittoSuperficie ? 1 : 0,
        // Correzione 4: comparto già in proprietà → niente riscatto da pagare
        // importi al centesimo / 1000: 5 decimali esatti, senza il rumore del double (15.367090000000001)
        'k_riscatto'                      => $dirittoSuperficie ? max(0.0, arrotondaImporto($riscatto['riscatto_netto'] / $millesimi, 5)) : 0.0,
        'k_affrancazione'                 => max(0.0, arrotondaImporto($affrancazione['corrispettivo'] / $millesimi, 5)),
        'omi_semestre'                    => $dettaglioRiscatto['periodo_omi'],
        'superficie_area'                 => $superficie,
        'valore_area_mq'                  => $valoreMq,
        'valore_area'                     => arrotondaImporto($riscatto['valore_area']),
        'quota_riscatto_lorda_base'       => $riscatto['quota_riscatto_lorda'] / $millesimi,
        'oneri_mq'                        => $riscatto['oneri_concessione_mq_rivalutato'],
        'quota_oneri_base'                => $riscatto['oneri_concessione_quota'] / $millesimi,
        'mese_rivalutazione'              => $meseRivalutazione,
        'indice_istat'                    => $istat,
        'data_convenzione'                => $dataConvenzione?->format('d-m-Y'),
        'giorni_differenza'               => $affrancazione['giorni_differenza'],
        'differenza_anni'                 => $affrancazione['differenza_in_anni'],
        'durata_convenzione'              => $durata,
        'riduzione_anni_residui'          => $affrancazione['coefficiente_riduzione'],
        'importo_diritti'                 => $importoDiritti,
        'forced'                          => (int) ($edificio['flag_k_riscatto_forzato'] ?? 0),
    ];
}

/**
 * JSON delle risposte dell'API PEEP. Testo non UTF-8 (dati importati da latin1)
 * sostituito con U+FFFD invece di far fallire json_encode(), che darebbe una
 * risposta vuota e romperebbe il simulatore senza segnalarlo.
 */
function peepJson(mixed $dati): string
{
    return json_encode(
        $dati,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
    );
}
