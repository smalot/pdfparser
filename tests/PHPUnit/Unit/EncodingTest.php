<?php

declare(strict_types=1);

namespace PHPUnitTests\Unit;

use PHPUnitTests\TestCase;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Encoding;
use Smalot\PdfParser\Encoding\AbstractEncoding;
use Smalot\PdfParser\Encoding\PDFDocEncoding;
use Smalot\PdfParser\Encoding\PostScriptGlyphs;
use Smalot\PdfParser\Exception\EncodingNotFoundException;
use Smalot\PdfParser\Header;

class EncodingTest extends TestCase
{
    public function testTranslateCharOnUnknownGlyph(): void
    {
        $encoding = new Encoding(new Document());

        $this->assertNull($encoding->translateChar('foo'));
    }

    /**
     * PDFDocEncoding must extend AbstractEncoding and provide a complete 256-entry
     * glyph translation table per ISO 32000-1:2008 Annex D, Table D.2.
     *
     * @see https://github.com/smalot/pdfparser/issues/699
     */
    public function testPdfDocEncodingExtendsAbstractEncoding(): void
    {
        $encoding = new PDFDocEncoding();

        $this->assertInstanceOf(AbstractEncoding::class, $encoding);

        $translations = $encoding->getTranslations();
        $this->assertCount(256, $translations);

        // Undefined control range and explicit undefined slots
        $this->assertSame('.notdef', $translations[0x00]);
        $this->assertSame('.notdef', $translations[0x17]);
        $this->assertSame('.notdef', $translations[0x7F]);
        $this->assertSame('.notdef', $translations[0x9F]);
        $this->assertSame('.notdef', $translations[0xAD]);

        // PDFDocEncoding diacritics (0x18..0x1F)
        $this->assertSame('breve', $translations[0x18]);
        $this->assertSame('ring', $translations[0x1E]);
        $this->assertSame('tilde', $translations[0x1F]);

        // ASCII range
        $this->assertSame('space', $translations[0x20]);
        $this->assertSame('quotesingle', $translations[0x27]);
        $this->assertSame('hyphen', $translations[0x2D]);
        $this->assertSame('grave', $translations[0x60]);
        $this->assertSame('asciitilde', $translations[0x7E]);

        // PDFDocEncoding-specific range (0x80..0xA0)
        $this->assertSame('bullet', $translations[0x80]);
        $this->assertSame('emdash', $translations[0x84]);
        $this->assertSame('fraction', $translations[0x87]);
        $this->assertSame('minus', $translations[0x8A]);
        $this->assertSame('fi', $translations[0x93]);
        $this->assertSame('fl', $translations[0x94]);
        $this->assertSame('dotlessi', $translations[0x9A]);
        $this->assertSame('zcaron', $translations[0x9E]);
        $this->assertSame('Euro', $translations[0xA0]);

        // Latin-1 supplement range (0xA1..0xFF)
        $this->assertSame('exclamdown', $translations[0xA1]);
        $this->assertSame('Ccedilla', $translations[0xC7]);
        $this->assertSame('ydieresis', $translations[0xFF]);

        // Every non-.notdef glyph name must resolve in PostScriptGlyphs
        foreach ($translations as $code => $glyph) {
            if ('.notdef' !== $glyph) {
                $this->assertNotNull(
                    PostScriptGlyphs::getCodePoint($glyph),
                    sprintf('Glyph "%s" at code 0x%02X is not present in PostScriptGlyphs', $glyph, $code)
                );
            }
        }
    }

    /**
     * Non-encoding helper classes inside Smalot\PdfParser\Encoding\ must be rejected
     * with EncodingNotFoundException rather than causing a fatal Error or TypeError.
     *
     * @see https://github.com/smalot/pdfparser/issues/699
     */
    public function testInitRejectsNonEncodingClassesInNamespace(): void
    {
        foreach (['AbstractEncoding', 'EncodingLocator', 'PostScriptGlyphs'] as $nonEncodingClass) {
            $header = new Header(['BaseEncoding' => new Element($nonEncodingClass)]);
            $encoding = new Encoding(new Document(), $header);

            try {
                $encoding->init();
                $this->fail('Expected EncodingNotFoundException for BaseEncoding "'.$nonEncodingClass.'".');
            } catch (EncodingNotFoundException $e) {
                $this->assertSame('Missing encoding data for: "'.$nonEncodingClass.'".', $e->getMessage());
            }
        }
    }
}
