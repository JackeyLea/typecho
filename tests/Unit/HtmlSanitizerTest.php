<?php

use PHPUnit\Framework\TestCase;
use Typecho\Security\HtmlSanitizer;

/**
 * 服务端 HTML 白名单测试。
 */
class HtmlSanitizerTest extends TestCase
{
    public function testRemovesScriptsEventsAndDangerousUrls()
    {
        $html = '<script>alert(1)</script>'
            . '<p onclick="alert(1)">hello</p>'
            . '<a href="javascript&colon;alert(1)">link</a>'
            . '<img src="data:text/html,<script>alert(1)</script>" alt="x">'
            . '<iframe src="https://evil.example"></iframe>';

        $clean = HtmlSanitizer::sanitize($html);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript', $clean);
        $this->assertStringNotContainsString('data:text/html', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringContainsString('hello', $clean);
    }

    public function testKeepsCommonMarkdownHtml()
    {
        $html = '<p>text</p><strong>bold</strong><pre><code class="lang-php">&lt;?php echo 1;</code></pre>'
            . '<table><thead><tr><th>h</th></tr></thead><tbody><tr><td>v</td></tr></tbody></table>'
            . '<img src="https://example.com/a.png" alt="a"><!--more--><p>after</p>';

        $clean = HtmlSanitizer::sanitize($html);

        foreach (['<p>', '<strong>', '<pre>', '<code class="lang-php">', '<table>', '<img', '<!--more-->'] as $needle) {
            $this->assertStringContainsString($needle, $clean);
        }
    }

    public function testAddsNoopenerForBlankTarget()
    {
        $clean = HtmlSanitizer::sanitize('<a href="https://example.com" target="_blank">x</a>');

        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
    }

    public function testUnwrapsUnknownTagsAndRemovesInlineStyle()
    {
        $clean = HtmlSanitizer::sanitize('<custom><span style="color:red">x</span></custom>');

        $this->assertStringNotContainsString('<custom', $clean);
        $this->assertStringNotContainsString('style=', $clean);
        $this->assertStringContainsString('<span>x</span>', $clean);
    }

    public function testInvalidUtf8FallsBackToEscapedText()
    {
        $clean = HtmlSanitizer::sanitize("bad\xC3\x28<script>");

        $this->assertNotSame('', $clean);
        $this->assertStringNotContainsString('<script', $clean);
    }
}
