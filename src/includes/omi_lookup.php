<?php
/**
 * Lettura della riga valori_omi di riferimento per una zona: condivisa da
 * api_omi.php e dal modulo PEEP, così le due API scelgono sempre lo stesso
 * valore OMI.
 */

require_once __DIR__ . '/db.php';

/**
 * Riga valori_omi più recente per zona, tipologia (Cod_Tip) e stato
 * conservativo della destinazione urbanistica. Se la combinazione non esiste
 * nella zona, il primo valore della zona (periodo più recente, massimo più alto).
 *
 * @return array<string, mixed>|null
 */
function omiRigaZona(string $zona, mixed $codTip, mixed $stato): ?array
{
    $riga = DB::queryOne(
        'SELECT * FROM valori_omi WHERE Zona = ? AND Cod_Tip = ? AND Stato = ? ORDER BY Periodo DESC LIMIT 1',
        [$zona, $codTip, $stato]
    );

    return $riga ?? DB::queryOne(
        'SELECT * FROM valori_omi WHERE Zona = ? ORDER BY Periodo DESC, Compr_max DESC LIMIT 1',
        [$zona]
    );
}
