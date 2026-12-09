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
 *   CRVs = CRV × 0,5  se diritto di superficie con durata 60-99 anni
 *
 * Il valore dell'area al mq viene dalla formula del valore venale
 * (calcolo.php, calcolaValoreVenale): mai duplicarla qui.
 *
 * Correzioni rispetto al software legacy (spec 2026-12-09-modulo-peep-design.md):
 * CRVs, ATC limitato alla durata, nessun arrotondamento intermedio degli oneri.
 */

/** Cambio lire/euro: gli oneri delle convenzioni storiche sono in lire/mq */
const PEEP_LIRE_PER_EURO = 1936.27;
/**
 * Riduzione del 25% dell'art. 37 c. 1, secondo periodo, DPR 327/2001
 * (espropri per "interventi di riforma economico-sociale"). Scelta
 * interpretativa del legacy, mantenuta in attesa dell'ufficio.
 */
const PEEP_PERCENTUALE_VALORE_VENALE = 0.75;
/** 60% del valore: L. 448/1998 art. 31 c. 48 */
const PEEP_ABBATTIMENTO_VALORE = 0.60;
/** 50% del corrispettivo c. 48: DM MEF 151/2020 art. 1 c. 1-2 */
const PEEP_QUOTA_AFFRANCAZIONE = 0.5;
/** CRVs: DM MEF 151/2020 art. 1 c. 3 */
const PEEP_COEFF_SUPERFICIE = 0.5;
const PEEP_DURATA_SUPERFICIE_MIN = 60;
const PEEP_DURATA_SUPERFICIE_MAX = 99;

/**
 * Valore dell'area al mq: valore venale unitario (VMR × destinazione ×
 * abbattimento, senza oneri di adattamento), arrotondato ai centesimi.
 */
function peepValoreMq(float $valoreOmi, float $coeffDestinazione, float $coeffAbbattimento): float
{
    $calcolo = calcolaValoreVenale($valoreOmi, $coeffDestinazione, $coeffAbbattimento, 1.0, false);

    return round($calcolo['valore_unitario'], 2);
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
    $oneriQuota = round($oneriRivalutati * $quota, 2);
    $quotaLorda = round($valoreArea * $quota, 2);
    $netto = $quotaLorda * PEEP_PERCENTUALE_VALORE_VENALE * PEEP_ABBATTIMENTO_VALORE - $oneriQuota;

    return [
        'valore_area'                     => $valoreArea,
        'quota_valore_area'               => round($valoreArea * $quota, 2),
        'oneri_concessione_mq_euro'       => round($corrispettivoLireMq / PEEP_LIRE_PER_EURO, 2),
        'oneri_concessione_euro'          => round($corrispettivoLireMq * $superficie / PEEP_LIRE_PER_EURO, 2),
        'oneri_concessione_mq_rivalutato' => round($oneriMqRivalutati, 2),
        'oneri_concessione_rivalutato'    => $oneriRivalutati,
        'oneri_concessione_quota'         => $oneriQuota,
        'quota_riscatto_lorda'            => $quotaLorda,
        'riscatto_netto'                  => max(0.0, round($netto, 2)),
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

    $coeffSuperficie = $dirittoSuperficie
        && $durata >= PEEP_DURATA_SUPERFICIE_MIN
        && $durata <= PEEP_DURATA_SUPERFICIE_MAX
        ? PEEP_COEFF_SUPERFICIE
        : 1.0;

    $riduzione = $durata > 0 ? ($durata - $atc) / $durata : 0.0;
    $corrispettivo = $riscattoNetto * PEEP_QUOTA_AFFRANCAZIONE * $riduzione * $coeffSuperficie;

    return [
        'data_convenzione'        => $tsConvenzione,
        'data_calcolo'            => $tsCalcolo,
        'giorni_differenza'       => $giorni,
        'differenza_in_anni'      => (float) $atc,
        'durata_convenzione'      => $durata,
        'costo_riscatto'          => $riscattoNetto,
        'riscatto_abbattuto'      => $riscattoNetto * PEEP_QUOTA_AFFRANCAZIONE,
        'coefficiente_riduzione'  => round($riduzione, 3),
        'coefficiente_superficie' => $coeffSuperficie,
        'corrispettivo'           => max(0.0, round($corrispettivo, 2)),
    ];
}
