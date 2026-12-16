<?php
use Typecho\Config;
use Typecho\Db;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Widget;
use Widget\Base\Comments;
use Widget\Base\Contents;
use Widget\Options;
use Widget\User;
use Widget\Contents\Post\Edit as PostEdit;

final class ContentTransactionTest extends SqliteTestCase
{
    private array $triggers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);

        $now = time();
        $this->db->query($this->db->insert('table.users')->rows([
            'name' => 'admin', 'password' => 'unused', 'mail' => 'admin@example.com',
            'screenName' => 'admin', 'created' => $now, 'activated' => $now,
            'logged' => $now, 'group' => 'administrator', 'authCode' => '',
        ]));

        foreach ([
            'theme' => 'default', 'plugins' => 'a:0:{}', 'secret' => 'transaction-test',
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();
        User::alloc()->simpleLogin(1, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->triggers as $trigger) {
            $this->db->query('DROP TRIGGER IF EXISTS ' . $trigger, Db::WRITE, '');
        }

        Widget::destroy();
        Plugin::init([]);
        parent::tearDown();
    }

    public function testSlugFailureRollsBackNewContent(): void
    {
        $this->createTrigger('fail_slug_insert', 'BEFORE UPDATE OF slug ON typecho_contents',
            "WHEN NEW.slug = 'force-fail' BEGIN SELECT RAISE(ABORT, 'forced slug failure'); END;");

        $this->expectSqlException(function () {
            $this->contents()->insert([
                'title' => 'rolled back', 'slug' => 'force-fail', 'text' => 'body', 'authorId' => 1,
            ]);
        }, 'forced slug failure');

        $this->assertSame(0, $this->countRows('contents'));
    }

    public function testSlugFailureRestoresPreviousContentAndSlug(): void
    {
        $contents = $this->contents();
        $cid = $contents->insert([
            'title' => 'original', 'slug' => 'original', 'text' => 'original body', 'authorId' => 1,
        ]);
        $this->createTrigger('fail_slug_update', 'BEFORE UPDATE OF slug ON typecho_contents',
            "WHEN NEW.slug = 'force-fail' BEGIN SELECT RAISE(ABORT, 'forced slug failure'); END;");

        $this->expectSqlException(function () use ($contents, $cid) {
            $contents->update(['title' => 'changed', 'slug' => 'force-fail'],
                $this->db->sql()->where('cid = ?', $cid));
        }, 'forced slug failure');

        $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame('original', $row['title']);
        $this->assertSame('original', $row['slug']);
        $this->assertSame('original body', $row['text']);
    }

    public function testCommentCounterFailureRollsBackInsertedComment(): void
    {
        $cid = $this->contents()->insert([
            'title' => 'comments', 'slug' => 'comments', 'text' => 'body', 'authorId' => 1,
        ]);
        $comments = $this->comments();
        $comments->insert($this->commentRows($cid, 'first'));
        $this->createTrigger('fail_comment_count', 'BEFORE UPDATE OF commentsNum ON typecho_contents',
            "WHEN NEW.commentsNum = 2 BEGIN SELECT RAISE(ABORT, 'forced counter failure'); END;");

        $this->expectSqlException(function () use ($comments, $cid) {
            $comments->insert($this->commentRows($cid, 'second'));
        }, 'forced counter failure');

        $this->assertSame(1, $this->countRows('comments'));
        $content = $this->db->fetchObject($this->db->select('commentsNum')
            ->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame(1, (int) $content->commentsNum);
    }

    public function testPublishFailureRestoresDeletedRevision(): void
    {
        $contents = $this->contents();
        $cid = $contents->insert([
            'title' => 'original', 'slug' => 'original', 'text' => 'original',
            'authorId' => 1, 'type' => 'post', 'status' => 'publish',
        ]);
        $revisionId = $contents->insert([
            'title' => 'draft', 'slug' => 'draft', 'text' => 'draft', 'authorId' => 1,
            'type' => 'revision', 'status' => 'publish', 'parent' => $cid,
        ]);
        $this->createTrigger('fail_publish', 'BEFORE UPDATE ON typecho_contents',
            "WHEN NEW.title = 'force-fail' BEGIN SELECT RAISE(ABORT, 'forced publish failure'); END;");

        $request = Request::getInstance();
        $post = new PostEdit(
            new Widget\Request($request, new Config(['cid' => $cid])),
            new Widget\Response($request, Response::getInstance())
        );
        $post->prepare();

        $publish = function () {
            $this->publish([
                'title' => 'force-fail', 'slug' => 'original', 'text' => 'changed',
                'created' => time(), 'visibility' => 'publish', 'authorId' => 1,
                'type' => 'post', 'status' => 'publish',
            ], false);
        };

        $this->expectSqlException(function () use ($publish, $post) {
            $publish->call($post);
        }, 'forced publish failure');

        $this->assertNotNull($this->db->fetchRow($this->db->select('cid')
            ->from('table.contents')->where('cid = ? AND type = ?', $revisionId, 'revision')));
        $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame('original', $row['title']);
    }

    private function expectSqlException(callable $callback, string $message): void
    {
        set_error_handler(function (): bool {
            return true;
        });

        try {
            $callback();
            $this->fail('Expected database exception was not raised');
        } catch (\Typecho\Db\Adapter\SQLException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    private function createTrigger(string $name, string $timing, string $body): void
    {
        $this->triggers[] = $name;
        $this->db->query("CREATE TRIGGER {$name} {$timing} {$body}", Db::WRITE, '');
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->fetchObject($this->db->select(['COUNT(*)' => 'count'])
            ->from('table.' . $table))->count;
    }

    private function commentRows(int $cid, string $text): array
    {
        return [
            'cid' => $cid, 'created' => time(), 'author' => 'commenter', 'authorId' => 0,
            'ownerId' => 1, 'mail' => 'commenter@example.com', 'url' => '', 'ip' => '127.0.0.1',
            'agent' => 'ContentTransactionTest/1.0', 'text' => $text,
            'type' => 'comment', 'status' => 'approved', 'parent' => 0,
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
