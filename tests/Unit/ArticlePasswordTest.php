<?php

use PHPUnit\Framework\TestCase;
use TypechoPlugin\ArticlePassword\Plugin;

/**
 * ArticlePassword 纯逻辑测试（不依赖数据库）。
 */
class ArticlePasswordTest extends TestCase
{
    private const SECRET = 'unit-test-secret';

    public function testSessionTokenRoundTrip()
    {
        $now = 1700000000;
        $token = Plugin::sessionToken(12, 34, $now + 3600, self::SECRET);

        $this->assertTrue(Plugin::sessionValid($token, 12, self::SECRET, $now));
        $this->assertFalse(Plugin::sessionValid($token, 13, self::SECRET, $now));
        $this->assertFalse(Plugin::sessionValid($token, 12, self::SECRET, $now + 3600));
    }

    public function testSessionTokenRejectsTamper()
    {
        $token = Plugin::sessionToken(12, 34, time() + 3600, self::SECRET);
        [$body] = explode('.', $token, 2);

        $this->assertFalse(Plugin::sessionValid($body . '.deadbeef', 12, self::SECRET, time()));
        $this->assertFalse(Plugin::sessionValid('not-a-token', 12, self::SECRET, time()));
        $this->assertFalse(Plugin::sessionValid(null, 12, self::SECRET, time()));
    }

    public function testCsrfAndIpHashAreStableAndScoped()
    {
        $this->assertSame(
            Plugin::csrfToken(5, self::SECRET),
            Plugin::csrfToken(5, self::SECRET)
        );
        $this->assertNotSame(
            Plugin::csrfToken(5, self::SECRET),
            Plugin::csrfToken(6, self::SECRET)
        );
        $this->assertNotSame(
            Plugin::csrfToken(5, self::SECRET),
            Plugin::csrfToken(5, 'other-secret')
        );

        $this->assertNotSame(
            Plugin::ipHash('1.2.3.4', self::SECRET),
            Plugin::ipHash('1.2.3.5', self::SECRET)
        );
    }

    public function testStateAndUsability()
    {
        $now = 1700000000;

        $active = ['status' => 'active', 'maxViews' => 2, 'views' => 1, 'expiresAt' => 0];
        $this->assertTrue(Plugin::isUsable($active, $now));
        $this->assertSame('active', Plugin::stateOf($active, $now));

        $exhausted = ['status' => 'active', 'maxViews' => 2, 'views' => 2, 'expiresAt' => 0];
        $this->assertFalse(Plugin::isUsable($exhausted, $now));
        $this->assertSame('exhausted', Plugin::stateOf($exhausted, $now));

        $expired = ['status' => 'active', 'maxViews' => 2, 'views' => 2, 'expiresAt' => $now];
        $this->assertFalse(Plugin::isUsable($expired, $now));
        $this->assertSame('expired', Plugin::stateOf($expired, $now));

        $revoked = ['status' => 'revoked', 'maxViews' => 0, 'views' => 0, 'expiresAt' => 0];
        $this->assertFalse(Plugin::isUsable($revoked, $now));
        $this->assertSame('revoked', Plugin::stateOf($revoked, $now));

        $forever = ['status' => 'active', 'maxViews' => 0, 'views' => 999, 'expiresAt' => 0];
        $this->assertTrue(Plugin::isUsable($forever, $now));
    }

    public function testExcerptFromText()
    {
        $markdown = '<!--markdown-->第一段 <b>内容</b>' . "\n\n" . '<!--more-->第二段';
        $this->assertSame('第一段 内容', Plugin::excerptFromText($markdown, 100));

        $html = '<p>Hello <strong>world</strong></p><div>More</div>';
        $this->assertSame('Hello worldMore', Plugin::excerptFromText($html, 100));

        $long = str_repeat('a', 300);
        $this->assertLessThanOrEqual(20, mb_strlen(Plugin::excerptFromText($long, 20), 'UTF-8'));
    }

    public function testSafeReturn()
    {
        $site = 'https://example.com/blog/';

        $this->assertSame('https://example.com/blog/post-1', Plugin::safeReturn(
            'https://example.com/blog/post-1', $site
        ));
        $this->assertSame('/blog/post-1', Plugin::safeReturn('/blog/post-1', $site));
        $this->assertSame($site, Plugin::safeReturn('https://evil.example/post', $site));
        $this->assertSame($site, Plugin::safeReturn('//evil.example/post', $site));
        $this->assertSame($site, Plugin::safeReturn('', $site));
    }
}
