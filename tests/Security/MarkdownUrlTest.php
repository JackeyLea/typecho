<?php
use PHPUnit\Framework\TestCase;
use Utils\Markdown;

final class MarkdownUrlTest extends TestCase
{
    public function testLiteralDangerousSchemeIsRejectedWithoutWarnings(): void
    {
        $this->assertSame('<p><a href="#">x</a></p>', Markdown::convert('[x](javascript:probe)'));
    }

    /**
     * @dataProvider dangerousUrlProvider
     */
    public function testEntityEncodedDangerousSchemesAreRejected(string $markdown): void
    {
        $html = Markdown::convert($markdown);

        $this->assertStringContainsString('href="#"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('javascript&', $html);
    }

    public static function dangerousUrlProvider(): array
    {
        return [
            'named colon in reference' => ["[x][id]\n\n[id]: javascript&colon;probe"],
            'numeric colon' => ['[x](javascript&#58;probe)'],
            'hexadecimal letter' => ['[x](jav&#x61;script:probe)'],
            'entity newline' => ['[x](java&NewLine;script:probe)'],
        ];
    }

    public function testDangerousLinkWithTitleUsesSafeHrefAndKeepsTitle(): void
    {
        $this->assertSame(
            '<p><a href="#" title="safe title">x</a></p>',
            Markdown::convert('[x](javascript:probe "safe title")')
        );
    }

    /**
     * @dataProvider safeUrlProvider
     */
    public function testSafeUrlsRemainUsable(string $markdown, string $expectedHref): void
    {
        $this->assertStringContainsString('href="' . $expectedHref . '"', Markdown::convert($markdown));
    }

    public static function safeUrlProvider(): array
    {
        return [
            'HTTPS with query string' => ['[x](https://example.com?a=1&b=2)', 'https://example.com?a=1&amp;b=2'],
            'email address' => ['[x](user@example.com)', 'mailto:user@example.com'],
            'relative path' => ['[x](/archives/1/)', '/archives/1/'],
            'fragment' => ['[x](#comments)', '#comments'],
        ];
    }

    public function testRawHtmlCanBeDisabledAndParserStateIsResetPerCall(): void
    {
        $script = '<script>probe()</script>';

        $this->assertSame($script, Markdown::convert($script, true));
        $this->assertStringNotContainsString('<script>', Markdown::convert($script, false));
        $this->assertSame($script, Markdown::convert($script, true));
    }
}
