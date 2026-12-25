<?php
use PHPUnit\Framework\TestCase;
use Typecho\Common;
use Typecho\ContentValidator;

final class ContentValidatorTest extends TestCase
{
    /**
     * @dataProvider validTextProvider
     */
    public function testValidTextIsAccepted($text): void
    {
        $this->assertNull(ContentValidator::validateText($text, 1024));
    }

    public static function validTextProvider(): array
    {
        return [
            'null optional body' => [null],
            'empty body' => [''],
            'ASCII and Markdown' => ['**bold** #param:0#'],
            'Chinese and emoji' => ['中文 😀 攻壳'],
            'quotes and slashes' => ["' \" \\ ? %"],
        ];
    }

    public function testNonStringTextIsRejectedWithoutTypeError(): void
    {
        $this->assertNotNull(ContentValidator::validateText(['nested'], 1024));
        $this->assertNotNull(ContentValidator::validateTitle(['nested']));
        $this->assertNotNull(ContentValidator::validateSlug(['nested']));
    }

    public function testInvalidUtf8AndNulAreRejected(): void
    {
        $this->assertNotNull(ContentValidator::validateText("before\xC3\x28after", 1024));
        $this->assertNotNull(ContentValidator::validateText("before\0after", 1024));
    }

    public function testByteLimitIsEnforced(): void
    {
        $this->assertNull(ContentValidator::validateText(str_repeat('a', 1024), 1024));
        $this->assertNotNull(ContentValidator::validateText(str_repeat('a', 1025), 1024));
    }

    public function testTitleLimitIsCheckedAfterEntityExpansion(): void
    {
        $this->assertNull(ContentValidator::validateTitle(str_repeat('a', 150)));
        $this->assertNotNull(ContentValidator::validateTitle(str_repeat('a', 151)));
        $this->assertNotNull(ContentValidator::validateTitle(str_repeat('&', 31)));
    }

    public function testSlugTruncationKeepsUtf8CharactersIntact(): void
    {
        $slug = Common::slugName(str_repeat('攻', 130));

        $this->assertSame(128, mb_strlen($slug, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($slug, 'UTF-8'));
    }

    public function testContentRowsValidateEveryProvidedField(): void
    {
        $this->assertNull(ContentValidator::validateContent([
            'title' => '中文标题',
            'text' => '正文',
            'slug' => 'slug',
        ]));
        $this->assertNotNull(ContentValidator::validateContent(['text' => "bad\0text"]));
        $this->assertNotNull(ContentValidator::validateContent(['title' => str_repeat('a', 151)]));
        $this->assertNotNull(ContentValidator::validateContent(['slug' => ['bad']]));
    }
}
