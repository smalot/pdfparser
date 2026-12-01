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
 * The text of a page keeps track of the XObjects it invokes, as each one
 * provides its text once per page. The effort of each invocation must not
 * grow with the number of previous ones: the content stream of a page can
 * invoke a form XObject a great many times, and such a stream compresses
 * well.
 *
 * This test extracts the text of a page, which invokes the same form 100,000
 * times (800 KB of content stream).
 *
 * The time budget is exceeded by far, if the effort grows quadratically with
 * the number of invocations.
 *
 * @see https://opensource.adobe.com/dc-acrobat-sdk-docs/pdfstandards/PDF32000_2008.pdf#page=225 ISO 32000-1:2008, 8.10 (form XObjects)
 */
final class FormXObjectRepeatedInvocationsTest extends AbstractPerformanceTest
{
    /**
     * @var positive-int
     */
    private const INVOCATIONS = 100000;

    /**
     * @var \Smalot\PdfParser\Document
     */
    protected $document;

    /**
     * @var \Smalot\PdfParser\XObject\Form
     */
    protected $form;

    public function init(): void
    {
        $this->document = $this->createDocument();
        $this->form = $this->createForm($this->document, 'BT (a) Tj ET');
    }

    public function run(): void
    {
        $textArray = $this->getTextArrayOfPage($this->document, str_repeat('/Fr0 Do ', self::INVOCATIONS), [
            'Fr0' => $this->form,
        ]);

        // The check makes sure the time was spent on extracting the text.
        if ([] === $textArray) {
            throw new \RuntimeException('Text of the form was not extracted.');
        }
    }

    public function getMaxEstimatedTime(): int
    {
        return 5;
    }
}
