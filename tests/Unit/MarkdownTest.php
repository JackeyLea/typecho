<?php
use PHPUnit\Framework\TestCase;
use Utils\Markdown;

final class MarkdownTest extends TestCase
{
    public function testValidMarkdownAndExistingHtmlPolicyAreUnchanged(): void
    {
        $this->assertSame('<p><strong>bold</strong></p>', Markdown::convert('**bold**'));
        $this->assertSame('<script>probe()</script>', Markdown::convert('<script>probe()</script>'));
    }

    public function testChineseEmojiAndSpecialCharactersRenderNormally(): void
    {
        $html = Markdown::convert("中文 😀 ' \" \\ ? %");

        $this->assertStringContainsString('中文 😀', $html);
        $this->assertStringContainsString('?', $html);
        $this->assertStringContainsString('%', $html);
    }

    public function testInvalidUtf8FallsBackToNonemptyPlainText(): void
    {
        $html = Markdown::convert("before\xC3\x28after");

        $this->assertNotSame('', $html);
        $this->assertStringContainsString('before', $html);
        $this->assertStringContainsString('after', $html);
    }

    public function testNulIsRemovedByPlainTextFallback(): void
    {
        $html = Markdown::convert("before\0after");

        $this->assertStringNotContainsString("\0", $html);
        $this->assertStringContainsString('beforeafter', $html);
    }

    public function testOversizedInputProducesBoundedPlainText(): void
    {
        $html = Markdown::convert(str_repeat('a', Markdown::MAX_INPUT_BYTES + 100));

        $this->assertLessThan(Markdown::MAX_INPUT_BYTES + 1024, strlen($html));
        $this->assertStringContainsString('…', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDeepNestingStopsAtTheDepthLimit(): void
    {
        ini_set('memory_limit', '64M');
        $html = Markdown::convert(str_repeat('>', 10000) . 'x');

        $this->assertLessThanOrEqual(64, substr_count($html, '<blockquote>'));
        $this->assertStringContainsString('x', $html);
        $this->assertSame('<p><strong>next</strong></p>', Markdown::convert('**next**'));
    }

    public function testSinglePipeTableDoesNotProduceOffsetWarning(): void
    {
        $html = Markdown::convert("h\n|--|\n|");

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<th>h</th>', $html);
    }

    public function testImageTitleUsesSeparateAltAndTitleAttributes(): void
    {
        $this->assertSame(
            '<p><img src="https://example.test/i" alt="a" title="t"></p>',
            Markdown::convert('![a](https://example.test/i "t")')
        );
    }
}
