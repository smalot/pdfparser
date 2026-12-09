<?php

/**
 * @file This file is part of the PdfParser library.
 *
 * @author  Konrad Abicht <k.abicht@gmail.com>
 *
 * @date    2026-09-22
 *
 * @license LGPLv3
 *
 * @url     <https://github.com/smalot/pdfparser>
 *
 *  PdfParser is a pdf library written in PHP, extraction oriented.
 *  Copyright (C) 2017 - Sébastien MALOT <sebastien@malot.fr>
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Lesser General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Lesser General Public License for more details.
 *
 *  You should have received a copy of the GNU Lesser General Public License
 *  along with this program.
 *  If not, see <http://www.pdfparser.org/sites/default/LICENSE.txt>.
 */

namespace PHPUnitTests\Integration;

use PHPUnitTests\TestCase;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\RawData\FilterHelper;

/**
 * Regression tests that the parser stays within bounded memory when it is given
 * pathological or malformed input: deeply nested objects, uncapped decompression
 * streams, and self-referential page trees.
 *
 * Each test asserts the behaviour the parser has with the corresponding limit in
 * place; without the limit the input would exhaust memory or recurse without
 * bound.
 *
 * @group robustness
 */
class RobustnessTest extends TestCase
{
    /**
     * A single object whose body is a deeply nested array makes
     * RawDataParser::getRawObject() recurse once per nesting level. With no depth
     * limit, a pathologically nested object exhausts memory (and, with more
     * headroom, the call stack). Reached by parseContent() alone.
     *
     * TO FIX: give getRawObject() a configurable maximum nesting depth (e.g. via
     * Config, with a sane default). When the limit is exceeded, stop descending
     * and return the partially parsed object instead of recursing further. Do not
     * throw — keep the library's lenient behaviour of returning incomplete results
     * rather than aborting the whole parse.
     */
    public function testDeeplyNestedArrayDoesNotExhaustMemory(): void
    {
        $depth = 150000;
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog >>',
            2 => str_repeat('[', $depth).str_repeat(']', $depth),
        ]);

        $document = $this->getParserInstance()->parseContent($pdf);

        // Reached only once getRawObject() is depth-bounded. Without a depth limit
        // the line above does not return (fatal at the recursion site).
        $this->assertInstanceOf(Document::class, $document);
    }

    /**
     * setDecodeMemoryLimit() bounds how far a single stream is decompressed, which
     * is the control against decompression amplification. With it set, a small
     * FlateDecode stream that would otherwise expand to hundreds of megabytes is
     * kept within the limit and parsing returns instead of exhausting memory.
     *
     * The default stays unlimited because a legitimate, highly compressible stream
     * (e.g. an image) cannot be told apart from a decompression bomb by size, so a
     * bounded default would truncate valid content.
     */
    public function testFlateDecodeIsBoundedWhenDecodeMemoryLimitSet(): void
    {
        // Built incrementally so the test itself never holds the expanded payload.
        $stream = $this->deflateZeroStream(300);
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog >>',
            2 => '<< /Length '.\strlen($stream)." /Filter /FlateDecode >>\nstream\n".$stream."\nendstream",
        ]);

        $config = new Config();
        $config->setDecodeMemoryLimit(10 * 1024 * 1024);

        $document = $this->getParserInstance($config)->parseContent($pdf);

        $this->assertInstanceOf(Document::class, $document);
    }

    /**
     * FilterHelper::decodeFilter() forwards $decodeMemoryLimit to FlateDecode but
     * not to LZWDecode or RunLengthDecode, so those filters expand their input
     * with no size limit even when one is configured. This test shows it for
     * RunLengthDecode without a process abort: the explicit limit is ignored.
     *
     * TO FIX: honour $decodeMemoryLimit in decodeFilterRunLengthDecode() AND
     * decodeFilterLZWDecode() — cap the output at the limit, or throw as
     * decodeFilterFlateDecode() does — and give them the same default bound.
     */
    public function testDecodeMemoryLimitIsHonoredByRunLengthDecode(): void
    {
        // "\x81\xFF" => 128 copies of 0xFF. 70000 pairs => ~8.75 MB decoded.
        $input = str_repeat("\x81\xff", 70000);
        $limit = 1024 * 1024; // 1 MB

        $filterHelper = new FilterHelper();

        try {
            $result = $filterHelper->decodeFilter('RunLengthDecode', $input, $limit);
        } catch (\Exception $e) {
            // Throwing when the limit is exceeded (like FlateDecode) is fine, too.
            $this->addToAssertionCount(1);

            return;
        }

        // It returned: with a limit set the output must not exceed it. (Kept
        // outside the try/catch above so PHPUnit's own assertion failure is not
        // swallowed by it.)
        $this->assertLessThanOrEqual(
            $limit,
            \strlen($result),
            'RunLengthDecode ignored the decode memory limit and returned an oversized string.'
        );
    }

    /**
     * A /Pages node whose /Kids references an ancestor (here: itself) makes
     * Pages::getPages() recurse indefinitely. Reached via Document::getPages() /
     * getText().
     *
     * TO FIX: track visited Pages nodes (or bound the depth) in Pages::getPages()
     * so a self-referential page tree cannot recurse forever; return the pages
     * collected so far.
     */
    public function testCyclicPageTreeDoesNotRecurseInfinitely(): void
    {
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [2 0 R] /Count 1 >>', // Kids references itself
        ]);

        $document = $this->getParserInstance()->parseContent($pdf);

        // Triggers Pages::getPages() -> without a cycle guard this would recurse
        // infinitely.
        $pages = $document->getPages();

        $this->assertIsArray($pages);
    }

    /**
     * A page tree that is a chain of many nested /Pages nodes, each with a single
     * /Pages kid, makes Pages::getPages() recurse once per level. Its cycle guard
     * must track the ancestors in one set shared by all levels: a set copied per
     * level grows quadratically with the depth (well over 2 GB at this depth), so
     * the parse would exhaust the suite's memory_limit instead of returning the
     * single page at the bottom of the chain.
     */
    public function testDeepPageTreeDoesNotExhaustMemory(): void
    {
        $depth = 10000;
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        for ($i = 2; $i <= $depth + 1; ++$i) {
            $objects[$i] = '<< /Type /Pages /Kids ['.($i + 1).' 0 R] /Count 1 >>';
        }
        $objects[$depth + 2] = '<< /Type /Page /Parent '.($depth + 1).' 0 R >>';

        $document = $this->getParserInstance()->parseContent($this->createPdf($objects));

        $this->assertCount(1, $document->getPages());
    }

    /**
     * A form XObject that invokes itself made Form::getText() recurse until
     * the memory was exhausted, a fatal error. The form is skipped while its
     * own content is parsed.
     */
    public function testFormXObjectInvokingItselfDoesNotRecurseInfinitely(): void
    {
        $text = $this->getTextOfPageInvokingForms('/Fm5 Do', [
            5 => 'BT (a) Tj ET /Fm5 Do',
        ]);

        $this->assertSame('a', $text);
    }

    /**
     * Same for two form XObjects that invoke each other.
     */
    public function testFormXObjectsInvokingEachOtherDoNotRecurseInfinitely(): void
    {
        $text = $this->getTextOfPageInvokingForms('/Fm5 Do', [
            5 => 'BT (a) Tj ET /Fm6 Do',
            6 => 'BT (b) Tj ET /Fm5 Do',
        ]);

        $this->assertSame('ab', $text);
    }

    /**
     * Each XObject provides its text once per page: a form XObject that a
     * page invokes twice provides its text once.
     */
    public function testFormXObjectInvokedTwiceProvidesItsTextOnce(): void
    {
        $text = $this->getTextOfPageInvokingForms('/Fm5 Do /Fm5 Do', [
            5 => 'BT (a) Tj ET',
        ]);

        $this->assertSame('a', $text);
    }

    /**
     * A chain of form XObjects, each of which invokes the next one twice,
     * made the number of invocations double with each form, without any
     * cycle: 2^41 - 1 invocations here. Each form provides its text once.
     */
    public function testFormXObjectsInvokingEachOtherSeveralTimesProvideTheirTextOnce(): void
    {
        $forms = [];
        for ($number = 5; $number < 45; ++$number) {
            $forms[$number] = 'BT (x) Tj ET /Fm'.($number + 1).' Do /Fm'.($number + 1).' Do';
        }
        $forms[45] = 'BT (x) Tj ET';

        $text = $this->getTextOfPageInvokingForms('/Fm5 Do', $forms);

        $this->assertSame(41, substr_count($text, 'x'));
    }

    /**
     * A page, which invokes itself as an XObject, made Page::getText()
     * recurse until the memory was exhausted.
     */
    public function testPageInvokingItselfAsXObjectDoesNotRecurseInfinitely(): void
    {
        $content = 'BT (a) Tj ET /Pg3 Do';
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /Resources << /XObject << /Pg3 3 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.\strlen($content)." >>\nstream\n".$content."\nendstream",
        ]);

        $text = $this->getParserInstance()->parseContent($pdf)->getText();

        $this->assertSame('a', $text);
    }

    /**
     * The XObjects invoked by a page don't prevent another page, or another
     * call for the same page, from providing their text. getTextArray() lost
     * the text of an XObject without /Type entry, as Page::getTextArray()
     * parses the content twice. A later getText() lost it too.
     */
    public function testXObjectProvidesItsTextOnEachPageAndCall(): void
    {
        $content = '/Fm6 Do /Fm7 Do';
        $resources = '/Resources << /XObject << /Fm6 6 0 R /Fm7 7 0 R >> >>';
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
            3 => '<< /Type /Page /Parent 2 0 R '.$resources.' /Contents 5 0 R >>',
            4 => '<< /Type /Page /Parent 2 0 R '.$resources.' /Contents 5 0 R >>',
            5 => '<< /Length '.\strlen($content)." >>\nstream\n".$content."\nendstream",
            // A form XObject without /Type entry is parsed as PDFObject
            6 => "<< /Subtype /Form /Length 12 >>\nstream\nBT (a) Tj ET\nendstream",
            7 => "<< /Type /XObject /Subtype /Form /Length 12 >>\nstream\nBT (b) Tj ET\nendstream",
        ]);

        $document = $this->getParserInstance()->parseContent($pdf);

        foreach ($document->getPages() as $page) {
            $this->assertSame(['a ', 'b '], $page->getTextArray());
            $this->assertSame(['a ', 'b '], $page->getTextArray());
        }
        foreach ($document->getPages() as $page) {
            $this->assertSame('a b  ', $page->getText());
        }
    }

    /**
     * Some writers leave out the "endobj" behind a stream. Read up to the next
     * "endobj", the content stream of a page took the dictionary of the page
     * written right after it: the page became its own content, and getText()
     * recursed without bound.
     */
    public function testContentStreamWithoutEndobjInFrontOfItsPage(): void
    {
        $content = 'BT /F1 12 Tf 72 712 Td (Hello) Tj ET';
        $pdf = $this->createPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [4 0 R] /Count 1 >>',
            3 => '<< /Length '.\strlen($content)." >>\nstream\n".$content."\nendstream",
            4 => '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R >> >> /Contents 3 0 R >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ]);
        // Same byte offsets, without the "endobj" behind the stream
        $pdf = str_replace("endstream\nendobj", "endstream\n      ", $pdf);

        $document = $this->getParserInstance()->parseContent($pdf);

        // Without the fix, the line below does not return (fatal at the recursion site).
        $this->assertSame('Hello', $document->getText());
    }

    /**
     * Provides the text of a document with a single page, which can invoke
     * the given form XObjects. Each form can invoke all of them too, the
     * name of a form is "Fm" followed by its object number.
     *
     * @param array<int, string> $forms object number (from 5 on) => content of the form
     */
    private function getTextOfPageInvokingForms(string $pageContent, array $forms): string
    {
        $xobjects = '';
        foreach (array_keys($forms) as $number) {
            $xobjects .= '/Fm'.$number.' '.$number.' 0 R ';
        }
        $resources = '/Resources << /XObject << '.$xobjects.'>> >>';

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R '.$resources.' /Contents 4 0 R >>',
            4 => '<< /Length '.\strlen($pageContent)." >>\nstream\n".$pageContent."\nendstream",
        ];
        foreach ($forms as $number => $content) {
            $objects[$number] = '<< /Type /XObject /Subtype /Form '.$resources
                .' /Length '.\strlen($content)." >>\nstream\n".$content."\nendstream";
        }

        return $this->getParserInstance()->parseContent($this->createPdf($objects))->getText();
    }

    /**
     * Build a zlib/deflate stream that expands to $mb megabytes of NUL bytes,
     * without ever holding the expanded data in memory.
     */
    private function deflateZeroStream(int $mb): string
    {
        $ctx = deflate_init(\ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $chunk = str_repeat("\0", 1024 * 1024); // 1 MB
        $out = '';
        for ($i = 0; $i < $mb; ++$i) {
            $out .= deflate_add($ctx, $chunk, \ZLIB_NO_FLUSH);
        }

        return $out.deflate_add($ctx, '', \ZLIB_FINISH);
    }
}
