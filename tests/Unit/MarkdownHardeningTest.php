<?php

use PHPUnit\Framework\TestCase;
use Typecho\Security\HtmlSanitizer;
use Utils\Markdown;

/**
 * Markdown 危险输入、深度和失败降级测试。
 */
class MarkdownHardeningTest extends TestCase
{
    public function testReferenceLinkCannotUseEntityEncodedJavascript()
    {
        $html = Markdown::convert("[x][id]\n\n[id]: javascript&colon;window.__probe=true");

        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringContainsString('href="#"', $html);
    }

    public function testScriptIsRemovedBySanitizer()
    {
        $html = Markdown::convert('<script>alert(1)</script>');
        $clean = HtmlSanitizer::sanitize($html);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('alert(1)', $clean);
    }

    public function testSinglePipeTableDoesNotWarn()
    {
        $html = Markdown::convert('|');

        $this->assertStringContainsString('|', $html);
    }

    public function testDeepNestingFallsBackWithoutMemoryBlowup()
    {
        $html = Markdown::convert(str_repeat('>', 10000) . 'x');

        $this->assertNotSame('', $html);
        $this->assertLessThan(200000, strlen($html));
    }

    public function testImageWithTitleIsEscaped()
    {
        $html = Markdown::convert('![a](https://example.com/a.png "t & <x>")');

        $this->assertStringContainsString('<img', $html);
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringNotContainsString('<x>', $html);
    }

    public function testInvalidUtf8ReturnsEscapedText()
    {
        $html = Markdown::convert("bad\xC3\x28");

        $this->assertNotSame('', $html);
        $this->assertStringNotContainsString("\xC3\x28", $html);
    }

    public function testLargeNormalMarkdownStillConverts()
    {
        $html = Markdown::convert('# title' . "\n\n" . str_repeat('normal paragraph ' . "\n\n", 5000));

        $this->assertStringContainsString('<h1>title</h1>', $html);
    }
}
