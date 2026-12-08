<?php

namespace AdyenPayment\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * html_entity_decode() around |escape restores the raw value, so the output is not escaped at all.
 */
class TemplateEscapingTest extends TestCase
{
    public function testNoTemplateDecodesEscapedOutput(): void
    {
        $offenders = [];
        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__ . '/../views/templates', RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($templates as $template) {
            if ($template->getExtension() !== 'tpl') {
                continue;
            }

            foreach (file($template->getPathname()) as $index => $line) {
                if (stripos($line, 'html_entity_decode') !== false) {
                    $offenders[] = $template->getFilename() . ':' . ($index + 1);
                }
            }
        }

        $this->assertSame([], $offenders);
    }
}
