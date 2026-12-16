<?php
use PHPUnit\Framework\TestCase;
use Typecho\Db;

/** Opt-in transaction checks against real MySQL/PostgreSQL servers. */
final class ServerTransactionTest extends TestCase
{
    /**
     * @dataProvider serverProvider
     */
    public function testCommitAndRollback(string $adapter, string $family): void
    {
        $db = $this->serverDb($adapter, $family, 'InnoDB');

        try {
            $db->transaction(function () use ($db) {
                $this->insertContent($db, 'committed');
            });
            $this->assertSame(1, $this->countContents($db));

            try {
                $db->transaction(function () use ($db) {
                    $this->insertContent($db, 'rolled back');
                    throw new RuntimeException('force rollback');
                });
            } catch (RuntimeException $e) {
                $this->assertSame('force rollback', $e->getMessage());
            }

            $this->assertSame(1, $this->countContents($db));
        } finally {
            $this->dropContents($db);
        }
    }

    /**
     * @dataProvider mysqlProvider
     */
    public function testMyisamIsRejectedBeforeStartingTransaction(string $adapter): void
    {
        $db = $this->serverDb($adapter, 'mysql', 'MyISAM');

        try {
            $this->expectException(\Typecho\Db\Exception::class);
            $this->expectExceptionMessage('InnoDB');
            $db->beginTransaction();
        } finally {
            $this->dropContents($db);
        }
    }

    public static function serverProvider(): array
    {
        return [
            'PDO MySQL' => ['Pdo_Mysql', 'mysql'],
            'MySQLi' => ['Mysqli', 'mysql'],
            'PDO PostgreSQL' => ['Pdo_Pgsql', 'pgsql'],
            'PostgreSQL' => ['Pgsql', 'pgsql'],
        ];
    }

    public static function mysqlProvider(): array
    {
        return [['Pdo_Mysql'], ['Mysqli']];
    }

    private function serverDb(string $adapter, string $family, string $engine): Db
    {
        $prefix = 'tx_';
        $config = $this->serverConfig($family);
        $db = new Db($adapter, $prefix);
        $db->addServer($config, Db::READ | Db::WRITE);

        $attempts = 0;
        while (true) {
            try {
                if ('mysql' === $family) {
                    $db->query('CREATE TABLE tx_contents (
                        cid INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        title VARCHAR(150), slug VARCHAR(150), text LONGTEXT,
                        created INT UNSIGNED, modified INT UNSIGNED,
                        type VARCHAR(32), status VARCHAR(32), authorId INT UNSIGNED
                    ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8', Db::WRITE, '');
                } else {
                    $db->query('CREATE TABLE tx_contents (
                        cid SERIAL PRIMARY KEY, title VARCHAR(150), slug VARCHAR(150), text TEXT,
                        created INTEGER, modified INTEGER,
                        type VARCHAR(32), status VARCHAR(32), "authorId" INTEGER
                    )', Db::WRITE, '');
                }
                break;
            } catch (\Throwable $e) {
                if (++$attempts >= 30) {
                    $this->markTestSkipped('Test database is not ready: ' . $e->getMessage());
                }
                usleep(500000);
            }
        }

        return $db;
    }

    private function serverConfig(string $family): array
    {
        if ('mysql' === $family) {
            $host = getenv('TYPECHO_TEST_MYSQL_HOST');
            if (false === $host) {
                $this->markTestSkipped('TYPECHO_TEST_MYSQL_* is not configured');
            }

            return [
                'host' => $host,
                'port' => (int) getenv('TYPECHO_TEST_MYSQL_PORT'),
                'database' => getenv('TYPECHO_TEST_MYSQL_DB'),
                'user' => getenv('TYPECHO_TEST_MYSQL_USER'),
                'password' => getenv('TYPECHO_TEST_MYSQL_PASS'),
                'charset' => 'utf8',
            ];
        }

        $host = getenv('TYPECHO_TEST_PGSQL_HOST');
        if (false === $host) {
            $this->markTestSkipped('TYPECHO_TEST_PGSQL_* is not configured');
        }

        return [
            'host' => $host,
            'port' => (int) getenv('TYPECHO_TEST_PGSQL_PORT'),
            'database' => getenv('TYPECHO_TEST_PGSQL_DB'),
            'user' => getenv('TYPECHO_TEST_PGSQL_USER'),
            'password' => getenv('TYPECHO_TEST_PGSQL_PASS'),
            'charset' => 'UTF8',
        ];
    }

    private function insertContent(Db $db, string $title): void
    {
        $db->query($db->insert('table.contents')->rows([
            'title' => $title,
            'slug' => strtolower($title),
            'created' => 1,
            'modified' => 1,
            'text' => 'body',
            'type' => 'post',
            'status' => 'publish',
            'authorId' => 1,
        ]), Db::WRITE, Db::INSERT);
    }

    private function countContents(Db $db): int
    {
        return (int) $db->fetchObject($db->select(['COUNT(*)' => 'count'])
            ->from('table.contents'))->count;
    }

    private function dropContents(Db $db): void
    {
        try {
            $db->query('DROP TABLE IF EXISTS tx_contents', Db::WRITE, '');
        } finally {
            $db->flushPool();
        }
    }
}
