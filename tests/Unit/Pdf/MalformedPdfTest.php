<?php

namespace Tests\Unit\Pdf;

use App\Services\Pdf\IncrementalStamper;
use App\Services\Pdf\PdfDocument;
use App\Services\Pdf\PdfException;
use App\Services\Pdf\PdfPageAppender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Pdf\Support\PdfFixtures;

/**
 * EA-7 (Q-02): the hand-written PDF code takes uploads from strangers (an invited signer can upload a document), so
 * whatever the bytes are it must either work or refuse with a PdfException. Any other exception, a hang or a runaway
 * allocation is a defect. Every case runs under a time and a memory ceiling.
 */
class MalformedPdfTest extends TestCase
{
    private const SECONDS = 5.0;

    private const MEMORY = 96 * 1024 * 1024;

    /** @return iterable<string, array{0: string}> */
    public static function corpus(): iterable
    {
        $good = PdfFixtures::all()['handmade classic xref (LF)']['bytes'];
        $objstm = (string) file_get_contents(PdfFixtures::DIR.'/pdflib-objstm-3page.pdf');

        yield 'empty' => [''];
        yield 'one byte' => ['%'];
        yield 'plain text' => [str_repeat("hello world\n", 200)];
        yield 'header only' => ["%PDF-1.7\n"];
        yield 'header and eof only' => ["%PDF-1.7\n%%EOF\n"];
        yield 'binary noise' => [random_bytes(4096)];
        yield 'startxref past the end' => [str_replace('startxref', "startxref\n99999999\n%junk", $good)];
        yield 'startxref pointing at itself' => [preg_replace('/startxref\s+\d+/', 'startxref 0', $good)];
        yield 'page tree that contains itself' => ["%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[2 0 R]/Count 1>>endobj\ntrailer<</Root 1 0 R/Size 3>>\n%%EOF"];
        yield 'absurd page count' => ["%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 9999999999>>endobj\ntrailer<</Root 1 0 R/Size 3>>\n%%EOF"];
        yield 'object that references itself' => ["%PDF-1.4\n1 0 obj 1 0 R endobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'deeply nested arrays' => ["%PDF-1.4\n1 0 obj".str_repeat('[', 20000).str_repeat(']', 20000)."endobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'deeply nested dictionaries' => ["%PDF-1.4\n1 0 obj".str_repeat('<</A', 20000).str_repeat('>>', 20000)."endobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'stream longer than the file' => ["%PDF-1.4\n1 0 obj<</Length 999999999>>\nstream\nabc\nendstream\nendobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'huge size in the trailer' => [str_replace('/Size ', '/Size 99999999', $good)];
        yield 'negative and oversized numbers' => ["%PDF-1.4\n1 0 obj<</A -99999999999999999999/B 1e999/C 99999999999999999999 0 R>>endobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'unterminated string and name' => ["%PDF-1.4\n1 0 obj<</A (never closed /B /\x00>>endobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF"];
        yield 'encrypted flag with no handler' => [str_replace('trailer', "trailer\n<</Encrypt 9 0 R>>\ntrailer", $good)];
        yield 'flate bomb in an object stream' => [self::flateBomb()];

        $len = strlen($good);
        foreach ([0.1, 0.3, 0.5, 0.7, 0.9, 0.99] as $cut) {
            yield 'truncated at '.(int) ($cut * 100).' percent' => [substr($good, 0, (int) ($len * $cut))];
        }
        $objLen = strlen($objstm);
        foreach ([0.3, 0.6, 0.95] as $cut) {
            yield 'object-stream file truncated at '.(int) ($cut * 100).' percent' => [substr($objstm, 0, (int) ($objLen * $cut))];
        }
        mt_srand(7);
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $n) {
            $b = $objstm;
            for ($i = 0; $i < 40; $i++) {
                $b[mt_rand(0, $objLen - 1)] = chr(mt_rand(0, 255));
            }
            yield "object-stream file with 40 random bytes changed (#$n)" => [$b];
        }
        foreach ([1, 2, 3, 4] as $n) {
            $b = $good;
            for ($i = 0; $i < 25; $i++) {
                $b[mt_rand(0, $len - 1)] = chr(mt_rand(0, 255));
            }
            yield "classic file with 25 random bytes changed (#$n)" => [$b];
        }
    }

    private static function flateBomb(): string
    {
        $inflated = gzcompress(str_repeat("\0", 64 * 1024 * 1024), 9);

        return "%PDF-1.5\n1 0 obj<</Type/ObjStm/N 1/First 4/Filter/FlateDecode/Length ".strlen($inflated)."/Extends 1 0 R>>\nstream\n".$inflated."\nendstream\nendobj\ntrailer<</Root 1 0 R/Size 2>>\n%%EOF";
    }

    /**
     * @param  callable(): mixed  $work
     */
    private function bounded(callable $work): void
    {
        $started = microtime(true);
        $memoryBefore = memory_get_peak_usage(true);
        try {
            $work();
        } catch (PdfException) {
            // A clean refusal is the right answer for bad input.
        }
        $this->assertLessThan(self::SECONDS, microtime(true) - $started, 'took too long');
        $this->assertLessThan(self::MEMORY, memory_get_peak_usage(true) - $memoryBefore, 'used too much memory');
    }

    #[DataProvider('corpus')]
    public function test_reading_it_works_or_refuses_cleanly(string $bytes): void
    {
        $this->bounded(function () use ($bytes) {
            $doc = PdfDocument::fromBytes($bytes);
            $doc->pageCount();
        });
    }

    #[DataProvider('corpus')]
    public function test_stamping_it_works_or_refuses_cleanly(string $bytes): void
    {
        $this->bounded(function () use ($bytes) {
            (new IncrementalStamper($bytes))->stampText(1, 10, 10, 100, 20, 'Signed')->toBytes();
        });
    }

    #[DataProvider('corpus')]
    public function test_appending_it_as_a_source_works_or_refuses_cleanly(string $bytes): void
    {
        $target = PdfFixtures::all()['handmade classic xref (LF)']['bytes'];
        $this->bounded(function () use ($target, $bytes) {
            (new PdfPageAppender)->appendPagesFrom($target, $bytes);
        });
    }
}
