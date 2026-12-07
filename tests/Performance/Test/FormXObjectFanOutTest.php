<?php

/**
 * @file This file is part of the PdfParser library.
 *
 * @license LGPLv3
 *
 * @url     <https://github.com/smalot/pdfparser>
 */

namespace PerformanceTests\Test;

use PerformanceTests\AbstractPerformanceTest;

/**
 * A form XObject can invoke other form XObjects. Without any cycle, a chain
 * of forms, each of which invokes the next one twice, makes the number of
 * invocations double with each form. A few kilobytes of PDF are enough to
 * keep getText() busy for hours.
 *
 * This test extracts the text of a page, which invokes the first form of a
 * chain of 16 forms (2^17 - 1 invocations, if none is skipped).
 *
 * The time budget is exceeded by far, if every invocation is parsed or if
 * the effort of each invocation grows with the number of previous ones.
 *
 * @see https://opensource.adobe.com/dc-acrobat-sdk-docs/pdfstandards/PDF32000_2008.pdf#page=225 ISO 32000-1:2008, 8.10 (form XObjects)
 */
final class FormXObjectFanOutTest extends AbstractPerformanceTest
{
    /**
     * @var positive-int
     */
    private const DEPTH = 16;

    /**
     * @var \Smalot\PdfParser\Document
     */
    protected $document;

    /**
     * @var \Smalot\PdfParser\XObject\Form first form of the chain
     */
    protected $form;

    public function init(): void
    {
        $this->document = $this->createDocument();

        // The last form provides "z", each other one "x" and invokes the
        // next one twice.
        $this->form = $this->createForm($this->document, 'BT (z) Tj ET');
        for ($i = 0; $i < self::DEPTH; ++$i) {
            $this->form = $this->createForm($this->document, 'BT (x) Tj ET /Fr0 Do /Fr0 Do', [
                'Fr0' => $this->form,
            ]);
        }
    }

    public function run(): void
    {
        $textArray = $this->getTextArrayOfPage($this->document, '/Fr0 Do', [
            'Fr0' => $this->form,
        ]);

        // The check makes sure the time was spent on extracting the text, down
        // to the last form of the chain.
        if (false === strpos(implode('', $textArray), 'z')) {
            throw new \RuntimeException('Text of the last form of the chain was not extracted.');
        }
    }

    public function getMaxEstimatedTime(): int
    {
        return 5;
    }
}
