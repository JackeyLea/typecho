<?php

use PHPUnit\Framework\TestCase;
use Typecho\ContentException;
use Typecho\ContentGuard;

/**
 * 保存边界的纯逻辑测试。
 */
class ContentGuardTest extends TestCase
{
    public function testAcceptsNormalUnicodeAndLargeBody()
    {
        $text = str_repeat('中文 emoji 😀 "quote" \\slash ', 1000);
        $this->assertSame($text, ContentGuard::text($text));

        $oneMiB = str_repeat('a', 1024 * 1024);
        $this->assertSame(strlen($oneMiB), strlen(ContentGuard::text($oneMiB)));
    }

    public function testRejectsNul()
    {
        $this->expectException(ContentException::class);
        $this->expectExceptionMessage('NUL');
        ContentGuard::text("a\0b");
    }

    public function testRejectsInvalidUtf8()
    {
        try {
            ContentGuard::text("bad\xC3\x28");
            $this->fail('expected ContentException');
        } catch (ContentException $e) {
            $this->assertSame('text', $e->getField());
        }
    }

    public function testRejectsOversizedBody()
    {
        $this->expectException(ContentException::class);
        ContentGuard::text(str_repeat('a', ContentGuard::MAX_TEXT_BYTES + 1));
    }

    public function testTitleEscapesAndChecksFinalLength()
    {
        $this->assertSame('a &amp; b', ContentGuard::title('a & b'));

        $atLimit = str_repeat('a', ContentGuard::MAX_TITLE_CHARS);
        $this->assertSame($atLimit, ContentGuard::title($atLimit));

        $this->expectException(ContentException::class);
        ContentGuard::title(str_repeat('&', ContentGuard::MAX_TITLE_CHARS));
    }

    public function testSlugKeepsValidUtf8AndLength()
    {
        $slug = ContentGuard::slug(str_repeat('中文', 200), 'post');

        $this->assertTrue(mb_check_encoding($slug, 'UTF-8'));
        $this->assertLessThanOrEqual(ContentGuard::MAX_SLUG_CHARS, mb_strlen($slug, 'UTF-8'));
        $this->assertNotSame('', $slug);
    }
}
