<?php

use PHPUnit\Framework\TestCase;
use Typecho\Security\Url;

/**
 * URL 实体编码与协议白名单测试。
 */
class UrlTest extends TestCase
{
    public function testBlocksEntityEncodedJavascript()
    {
        $this->assertSame('#', Url::sanitize('javascript&colon;window.__probe=true'));
        $this->assertSame('#', Url::sanitize('javascript&#58;alert(1)'));
        $this->assertSame('#', Url::sanitize('javascript&#x3a;alert(1)'));
        $this->assertSame('#', Url::sanitize('java&Tab;script:alert(1)'));
        $this->assertSame('#', Url::sanitize('data:text/html,<script>alert(1)</script>'));
        $this->assertSame('#', Url::sanitize('vbscript:msgbox(1)'));
        $this->assertSame('#', Url::sanitize('file:///etc/passwd'));
    }

    public function testAllowsHttpHttpsMailtoAndRelative()
    {
        $this->assertSame(
            'https://example.com/a?b=1&c=2',
            Url::sanitize('https://example.com/a?b=1&amp;c=2')
        );
        $this->assertSame('mailto:a@b.com', Url::sanitize('mailto:a@b.com'));
        $this->assertSame('#', Url::sanitize('mailto:a@b.com', false));
        $this->assertSame('/path?q=1', Url::sanitize('/path?q=1'));
        $this->assertSame('#anchor', Url::sanitize('#anchor'));
        $this->assertSame('//example.com/a', Url::sanitize('//example.com/a'));
        $this->assertSame('foo/bar', Url::sanitize('foo/bar'));
    }

    public function testRejectsControlCharactersAndBadUtf8()
    {
        $this->assertSame('#', Url::sanitize("java\nscript:alert(1)"));
        $this->assertSame('#', Url::sanitize("bad\xC3\x28"));
    }
}
