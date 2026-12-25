<?php
use Typecho\Config;
use Typecho\Db;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Widget;
use Widget\Base\Comments;
use Widget\Base\Contents;
use Widget\Comments\Edit as CommentsEdit;
use Widget\Contents\Post\Edit as PostEdit;
use Widget\Options;
use Widget\User;

class CapturingWidgetResponse extends \Typecho\Widget\Response
{
    public array $json = [];
    public int $status = 200;

    public function setStatus(int $code): \Typecho\Widget\Response
    {
        $this->status = $code;
        return $this;
    }

    public function throwJson($message)
    {
        $this->json = $message;
        throw new \Typecho\Widget\Terminal('captured');
    }
}

final class AjaxWriteErrorTest extends SqliteTestCase
{
    private array $server;
    private array $triggers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);
        $this->server = $_SERVER;
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';

        $now = time();
        $this->db->query($this->db->insert('table.users')->rows([
            'name' => 'admin', 'password' => 'unused', 'mail' => 'admin@example.com',
            'screenName' => 'admin', 'created' => $now, 'activated' => $now,
            'logged' => $now, 'group' => 'administrator', 'authCode' => '',
        ]));
        foreach ([
            'theme' => 'default', 'plugins' => 'a:0:{}', 'secret' => 'ajax-error-test',
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();
        User::alloc()->simpleLogin(1, true);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        foreach ($this->triggers as $trigger) {
            $this->db->query('DROP TRIGGER IF EXISTS ' . $trigger, Db::WRITE, '');
        }
        Widget::destroy();
        Plugin::init([]);
        parent::tearDown();
    }

    public function testAutosaveReturnsGenericJsonAndRollsBack(): void
    {
        $this->createTrigger('fail_autosave', 'BEFORE INSERT ON typecho_contents',
            "BEGIN SELECT RAISE(ABORT, 'sensitive driver detail'); END;");
        $request = Request::getInstance();
        $response = new CapturingWidgetResponse($request, Response::getInstance());
        $post = new PostEdit(new Widget\Request($request, new Config([
            'title' => 'failed post', 'text' => 'body', 'slug' => 'failed-post', 'do' => 'save',
        ])), $response);

        $this->capture(function () use ($post) {
            $post->writePost();
        }, $response);

        $this->assertSame(0, $response->json['success']);
        $this->assertSame(500, $response->status);
        $this->assertStringNotContainsString('sensitive driver detail', $response->json['message']);
        $this->assertSame(0, $this->countRows('contents'));
    }

    public function testCommentEditReturnsGenericJsonAndPreservesOriginal(): void
    {
        $contents = $this->contents();
        $cid = $contents->insert([
            'title' => 'comments', 'slug' => 'comments', 'text' => 'body', 'authorId' => 1,
        ]);
        $comments = $this->comments();
        $coid = $comments->insert([
            'cid' => $cid, 'created' => time(), 'author' => 'original', 'authorId' => 0,
            'ownerId' => 1, 'mail' => 'original@example.com', 'url' => '', 'ip' => '127.0.0.1',
            'agent' => 'AjaxWriteErrorTest/1.0', 'text' => 'original',
            'type' => 'comment', 'status' => 'approved', 'parent' => 0,
        ]);
        $this->createTrigger('fail_comment_edit', 'BEFORE UPDATE ON typecho_comments',
            "BEGIN SELECT RAISE(ABORT, 'sensitive driver detail'); END;");

        $request = Request::getInstance();
        $response = new CapturingWidgetResponse($request, Response::getInstance());
        $edit = new CommentsEdit(new Widget\Request($request, new Config([
            'coid' => $coid, 'text' => 'changed', 'author' => 'changed',
            'mail' => 'changed@example.com', 'url' => '',
        ])), $response);

        $this->capture(function () use ($edit) {
            $edit->editComment();
        }, $response);

        $this->assertSame(0, $response->json['success']);
        $this->assertSame(500, $response->status);
        $this->assertStringNotContainsString('sensitive driver detail', $response->json['message']);
        $comment = $this->db->fetchRow($this->db->select()->from('table.comments')->where('coid = ?', $coid));
        $this->assertSame('original', $comment['text']);
    }

    private function capture(callable $callback, CapturingWidgetResponse $response): void
    {
        set_error_handler(function (): bool {
            return true;
        });

        try {
            $callback();
            $this->fail('Expected JSON response was not captured');
        } catch (\Typecho\Widget\Terminal $e) {
            $this->assertSame('captured', $e->getMessage());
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
