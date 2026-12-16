<?php
use Typecho\Config;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Widget;
use Widget\Base\Comments;
use Widget\Options;

final class CommentMarkdownTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);

        foreach ([
            'theme' => 'default',
            'plugins' => 'a:0:{}',
            'secret' => 'comment-markdown-secret',
            'commentsMarkdown' => 1,
            'commentsHTMLTagAllowed' => null,
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();

        $now = time();
        $this->db->query($this->db->insert('table.contents')->rows([
            'cid' => 1,
            'title' => 'post',
            'slug' => 'post',
            'created' => $now,
            'modified' => $now,
            'text' => 'body',
            'authorId' => 1,
            'type' => 'post',
            'status' => 'publish',
        ]));
    }

    protected function tearDown(): void
    {
        Widget::destroy();
        Plugin::init([]);
        parent::tearDown();
    }

    public function testCommentMarkdownUsesSafeRenderer(): void
    {
        $this->assertStringContainsString('bold', $this->render('**bold**'));
        $this->assertStringContainsString('before', $this->render("before\xC3\x28after"));
        $this->assertStringContainsString('after', $this->render("before\xC3\x28after"));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDeepCommentCannotExhaustRequestMemory(): void
    {
        ini_set('memory_limit', '64M');
        $html = $this->render(str_repeat('>', 10000) . 'x');

        $this->assertNotSame('', $html);
        $this->assertStringContainsString('x', $html);
    }

    private function render(string $text): string
    {
        $request = Request::getInstance();
        $comments = new Comments(
            new Widget\Request($request, new Config()),
            new Widget\Response($request, Response::getInstance())
        );
        $comments->push([
            'coid' => 1,
            'cid' => 1,
            'created' => time(),
            'author' => 'commenter',
            'authorId' => 0,
            'ownerId' => 1,
            'mail' => 'commenter@example.com',
            'url' => '',
            'ip' => '127.0.0.1',
            'agent' => 'CommentMarkdownTest/1.0',
            'text' => $text,
            'type' => 'comment',
            'status' => 'approved',
            'parent' => 0,
        ]);

        return (string) $comments->content;
    }
}
