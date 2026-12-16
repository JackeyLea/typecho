<?php
use Typecho\Config;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Widget;
use Widget\Base\Comments;
use Widget\Base\Contents;
use Widget\Options;
use Widget\User;
use Widget\Contents\Post\Edit as PostEdit;

final class ContentValidationTest extends SqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);

        $now = time();
        $this->db->query($this->db->insert('table.users')->rows([
            'name' => 'admin',
            'password' => 'not-used',
            'mail' => 'admin@example.com',
            'screenName' => 'admin',
            'created' => $now,
            'activated' => $now,
            'logged' => $now,
            'group' => 'administrator',
            'authCode' => '',
        ]));

        foreach ([
            'theme' => 'default',
            'plugins' => 'a:0:{}',
            'secret' => 'content-validation-secret',
            'markdown' => 1,
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();
        User::alloc()->simpleLogin(1, true);
    }

    protected function tearDown(): void
    {
        Widget::destroy();
        Plugin::init([]);
        parent::tearDown();
    }

    public function testValidArticleAndCommentRoundTrip(): void
    {
        $contents = $this->contents();
        $cid = $contents->insert([
            'title' => '中文 😀',
            'slug' => 'valid-content',
            'text' => "**bold** 中文 😀 ' \" \\ #param:0#",
            'authorId' => 1,
            'type' => 'post',
            'status' => 'publish',
        ]);
        $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));

        $this->assertSame('中文 😀', $row['title']);
        $this->assertSame("**bold** 中文 😀 ' \" \\ #param:0#", $row['text']);
        $this->assertSame('valid-content', $row['slug']);

        $comments = $this->comments();
        $coid = $comments->insert($this->commentRows($cid, "评论 😀 ' \" \\"));
        $comment = $this->db->fetchRow($this->db->select()->from('table.comments')->where('coid = ?', $coid));
        $this->assertSame("评论 😀 ' \" \\", $comment['text']);
    }

    public function testInvalidArticleInsertDoesNotWriteAnything(): void
    {
        $this->assertRejected(function () {
            $this->contents()->insert([
                'title' => 'invalid',
                'text' => "before\0after",
                'authorId' => 1,
            ]);
        });

        $this->assertSame(0, $this->countRows('contents'));
    }

    public function testInvalidArticleUpdateLeavesOriginalRowUntouched(): void
    {
        $contents = $this->contents();
        $cid = $contents->insert([
            'title' => 'original',
            'slug' => 'original',
            'text' => 'original text',
            'authorId' => 1,
        ]);

        $this->assertRejected(function () use ($cid) {
            $this->contents()->update(['text' => ['not-a-string']],
                $this->db->sql()->where('cid = ?', $cid));
        });

        $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame('original text', $row['text']);
        $this->assertSame('original', $row['slug']);
    }

    public function testTitleAndBodyLimitsAreCheckedBeforeWriting(): void
    {
        $this->assertRejected(function () {
            $this->contents()->insert([
                'title' => str_repeat('&', 31),
                'text' => 'valid',
                'authorId' => 1,
            ]);
        });

        $this->assertRejected(function () {
            $this->contents()->insert([
                'title' => 'oversized',
                'text' => str_repeat('a', 1048577),
                'authorId' => 1,
            ]);
        });

        $this->assertSame(0, $this->countRows('contents'));
    }

    public function testInvalidCommentInsertAndUpdateDoNotChangeDataOrCounters(): void
    {
        $cid = $this->contents()->insert([
            'title' => 'comments', 'slug' => 'comments', 'text' => 'body', 'authorId' => 1,
        ]);
        $comments = $this->comments();
        $coid = $comments->insert($this->commentRows($cid, 'original comment'));

        $this->assertRejected(function () use ($cid) {
            $this->comments()->insert($this->commentRows($cid, "bad\0comment"));
        });
        $this->assertSame(1, $this->countRows('comments'));

        $this->assertRejected(function () use ($coid) {
            $this->comments()->update(['text' => str_repeat('a', 65537)],
                $this->db->sql()->where('coid = ?', $coid));
        });

        $comment = $this->db->fetchRow($this->db->select()->from('table.comments')->where('coid = ?', $coid));
        $this->assertSame('original comment', $comment['text']);
        $content = $this->db->fetchObject($this->db->select('commentsNum')
            ->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame(1, (int) $content->commentsNum);
    }

    public function testPostRejectsInvalidTextReturnedByWritePlugin(): void
    {
        Plugin::factory(PostEdit::class)->write = function (array $contents): array {
            $contents['text'] = ['not-a-string'];
            return $contents;
        };

        $request = Request::getInstance();
        $post = new PostEdit(
            new Widget\Request($request, new Config([
                'title' => 'invalid',
                'text' => ['not-a-string'],
                'markdown' => '1',
                'do' => 'save',
            ])),
            new Widget\Response($request, Response::getInstance())
        );

        try {
            $post->writePost();
            $this->fail('Array text was not rejected');
        } catch (\Typecho\Widget\Exception $e) {
            $this->assertSame(400, $e->getCode());
        }

        $this->assertSame(0, $this->countRows('contents'));
    }

    private function assertRejected(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Invalid content was not rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(400, $e->getCode());
        }
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->fetchObject($this->db->select(['COUNT(*)' => 'count'])
            ->from('table.' . $table))->count;
    }

    private function commentRows(int $cid, string $text): array
    {
        return [
            'cid' => $cid,
            'created' => time(),
            'author' => 'commenter',
            'authorId' => 0,
            'ownerId' => 1,
            'mail' => 'commenter@example.com',
            'url' => '',
            'ip' => '127.0.0.1',
            'agent' => 'ContentValidationTest/1.0',
            'text' => $text,
            'type' => 'comment',
            'status' => 'approved',
            'parent' => 0,
        ];
    }

    private function contents(): Contents
    {
        $request = Request::getInstance();
        return new Contents(
            new Widget\Request($request, new Config()),
            new Widget\Response($request, Response::getInstance())
        );
    }

    private function comments(): Comments
    {
        $request = Request::getInstance();
        return new Comments(
            new Widget\Request($request, new Config()),
            new Widget\Response($request, Response::getInstance())
        );
    }
}
