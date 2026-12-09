<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class UploadChunkTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/vv-test-' . bin2hex(random_bytes(6));
        mkdir($this->base);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->base . '/*') ?: [] as $d) {
            is_dir($d) ? rmdir($d) : unlink($d);
        }
        rmdir($this->base);
    }

    /** Scrive un pezzo come se fosse arrivato in upload */
    private function pezzo(string $contenuto): string
    {
        $tmp = (string) tempnam($this->base, 'in');
        file_put_contents($tmp, $contenuto);

        return $tmp;
    }

    public function testIdValido(): void
    {
        self::assertTrue(chunkIdValido(str_repeat('a1', 16)));
        self::assertFalse(chunkIdValido('../../etc'));
        self::assertFalse(chunkIdValido(str_repeat('A', 32)));
        self::assertFalse(chunkIdValido(['x']));
    }

    public function testCartellaLegataAllaSessione(): void
    {
        $id = str_repeat('ab', 16);

        self::assertNotSame(chunkCartella($this->base, 'sessione1', $id), chunkCartella($this->base, 'sessione2', $id));
        self::assertStringStartsWith($this->base . '/vv-chunk-', chunkCartella($this->base, 's', $id));
    }

    public function testRicomposizioneInOrdine(): void
    {
        $dir = chunkCartella($this->base, 's', str_repeat('cd', 16));
        // arrivano in ordine sparso
        self::assertNull(chunkSalva($dir, 2, 3, $this->pezzo('C'), 1));
        self::assertNull(chunkSalva($dir, 0, 3, $this->pezzo('AA'), 2));
        self::assertNull(chunkSalva($dir, 1, 3, $this->pezzo('B'), 1));

        $dest = $this->base . '/out';
        self::assertNull(chunkAssembla($dir, 3, $dest, 100));
        self::assertSame('AABC', file_get_contents($dest));
        self::assertFalse(is_dir($dir), 'i pezzi vanno rimossi dopo la ricomposizione');
    }

    public function testPezzoMancante(): void
    {
        $dir = chunkCartella($this->base, 's', str_repeat('ef', 16));
        chunkSalva($dir, 0, 2, $this->pezzo('A'), 1);

        self::assertNotNull(chunkAssembla($dir, 2, $this->base . '/out', 100));
    }

    public function testTotaleIncoerenteRifiutato(): void
    {
        $dir = chunkCartella($this->base, 's', str_repeat('01', 16));
        self::assertNull(chunkSalva($dir, 0, 2, $this->pezzo('A'), 1));

        self::assertNotNull(chunkSalva($dir, 1, 5, $this->pezzo('B'), 1));
        self::assertNotNull(chunkAssembla($dir, 5, $this->base . '/out', 100));
    }

    public function testLimitiSulPezzo(): void
    {
        $dir = chunkCartella($this->base, 's', str_repeat('23', 16));

        self::assertNotNull(chunkSalva($dir, 0, 1, $this->pezzo('A'), CHUNK_MAX_BYTES + 1), 'pezzo troppo grande');
        self::assertNotNull(chunkSalva($dir, 3, 2, $this->pezzo('A'), 1), 'indice oltre il totale');
        self::assertNotNull(chunkSalva($dir, -1, 2, $this->pezzo('A'), 1), 'indice negativo');
        self::assertNotNull(chunkSalva($dir, 0, CHUNK_MAX_PARTI + 1, $this->pezzo('A'), 1), 'troppi pezzi');
    }

    public function testTotaleOltreIlLimite(): void
    {
        $dir = chunkCartella($this->base, 's', str_repeat('45', 16));
        chunkSalva($dir, 0, 2, $this->pezzo('AAAA'), 4);
        chunkSalva($dir, 1, 2, $this->pezzo('BBBB'), 4);

        self::assertNotNull(chunkAssembla($dir, 2, $this->base . '/out', 7));
        self::assertFalse(is_file($this->base . '/out'));
    }

    public function testPuliziaDeiCaricamentiAbbandonati(): void
    {
        $vecchia = chunkCartella($this->base, 's', str_repeat('67', 16));
        $nuova = chunkCartella($this->base, 's', str_repeat('89', 16));
        chunkSalva($vecchia, 0, 2, $this->pezzo('A'), 1);
        chunkSalva($nuova, 0, 2, $this->pezzo('B'), 1);
        touch($vecchia, time() - 7200);

        chunkPulisciVecchi($this->base, 3600, time());

        self::assertFalse(is_dir($vecchia));
        self::assertTrue(is_dir($nuova));
    }
}
