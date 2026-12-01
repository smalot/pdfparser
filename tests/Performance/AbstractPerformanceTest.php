<?php

namespace PerformanceTests;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form;

abstract class AbstractPerformanceTest
{
    /**
     * Initializes the test (eg, fetches the files etc).
     */
    abstract public function init(): void;

    /**
     * Executes the test.
     */
    abstract public function run(): void;

    /**
     * Returns the time over which the test is considered a fail.
     */
    abstract public function getMaxEstimatedTime(): int;

    /**
     * Provides the text array of a page, whose content stream invokes a form
     * XObject with the given content.
     */
    protected function getTextArrayOfFormContent(string $content): array
    {
        $document = $this->createDocument();

        return $this->getTextArrayOfPage($document, '/Fr0 Do', [
            'Fr0' => $this->createForm($document, $content),
        ]);
    }

    protected function createDocument(): Document
    {
        $document = new Document();
        $document->init();

        return $document;
    }

    /**
     * Creates a form XObject, whose content stream can invoke the given
     * XObjects.
     *
     * @param array<string, PDFObject> $xobjects name => XObject
     */
    protected function createForm(Document $document, string $content, array $xobjects = []): Form
    {
        $header = [] === $xobjects ? null : new Header([
            'Resources' => new Header([
                'XObject' => new Header($xobjects),
            ]),
        ]);

        return new Form($document, $header, $content, new Config());
    }

    /**
     * Provides the text array of a page with the given content stream, which
     * can invoke the given XObjects.
     *
     * @param array<string, PDFObject> $xobjects name => XObject
     */
    protected function getTextArrayOfPage(Document $document, string $content, array $xobjects): array
    {
        $header = new Header([
            'Resources' => new Header([
                'XObject' => new Header($xobjects),
            ]),
            'Contents' => new ElementArray([new Element($content, $document)], $document),
        ]);

        return (new Page($document, $header))->getTextArray();
    }
}
