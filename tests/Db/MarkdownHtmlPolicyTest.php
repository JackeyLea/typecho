<?php
use Typecho\Config;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Widget;
use Widget\Base\Contents;
use Widget\Options;

final class MarkdownHtmlPolicyTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);

        foreach ([
            'theme' => 'default',
            'plugins' => 'a:0:{}',
            'secret' => 'markdown-html-policy-secret',
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();
    }

    protected function tearDown(): void
    {
        Widget::destroy();
        Plugin::init([]);
        parent::tearDown();
    }

    public function testContentKeepsRawHtmlByDefault(): void
    {
        $this->assertStringContainsString('<script>probe()</script>', $this->render());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testContentCanDisableRawHtmlThroughConfiguration(): void
    {
        define('__TYPECHO_MARKDOWN_ALLOW_HTML__', false);

        $this->assertStringNotContainsString('<script>', $this->render());
    }

    private function render(): string
    {
        $request = Request::getInstance();
        $contents = new Contents(
            new Widget\Request($request, new Config()),
            new Widget\Response($request, Response::getInstance())
        );
        $contents->push([
            'cid' => 1,
            'title' => 'post',
            'slug' => 'post',
            'created' => time(),
            'modified' => time(),
            'text' => '<!--markdown--><script>probe()</script>',
            'order' => 0,
            'authorId' => 1,
            'template' => null,
            'type' => 'post',
            'status' => 'publish',
            'password' => null,
            'commentsNum' => 0,
            'allowComment' => 1,
            'allowPing' => 0,
            'allowFeed' => 1,
            'parent' => 0,
        ]);

        return (string) $contents->content;
    }
}
