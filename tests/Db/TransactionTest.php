<?php

final class TransactionTest extends SqliteTestCase
{
    public function testTransactionCommitsCallbackWrites(): void
    {
        $cid = $this->db->transaction(function () {
            return $this->insertContent('committed');
        });

        $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
        $this->assertSame('committed', $row['title']);
    }

    public function testTransactionRollsBackAllWritesOnException(): void
    {
        try {
            $this->db->transaction(function () {
                $this->insertContent('rolled-back');
                throw new RuntimeException('force rollback');
            });
            $this->fail('Exception was not propagated');
        } catch (RuntimeException $e) {
            $this->assertSame('force rollback', $e->getMessage());
        }

        $this->assertSame(0, $this->countContents());
    }

    public function testTransactionReadsItsOwnUncommittedWrites(): void
    {
        $cid = $this->db->transaction(function () {
            $cid = $this->insertContent('read-your-writes');
            $row = $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
            $this->assertSame('read-your-writes', $row['title']);
            return $cid;
        });

        $this->assertSame(1, $this->countContents());
    }

    public function testNestedCallbacksJoinTheOutermostTransaction(): void
    {
        $this->db->transaction(function () {
            $this->insertContent('outer');

            $this->db->transaction(function () {
                $this->insertContent('inner');
            });

            $this->assertSame(2, $this->countContents());
        });

        $this->assertSame(2, $this->countContents());
    }

    public function testNestedCallbackExceptionRollsBackTheOutermostTransaction(): void
    {
        try {
            $this->db->transaction(function () {
                $this->insertContent('outer');

                $this->db->transaction(function () {
                    $this->insertContent('inner');
                    throw new RuntimeException('inner failure');
                });
            });
        } catch (RuntimeException $e) {
            $this->assertSame('inner failure', $e->getMessage());
        }

        $this->assertSame(0, $this->countContents());
    }

    public function testExplicitNestedBeginIsRejectedAndCanRollback(): void
    {
        $this->db->beginTransaction();

        try {
            $this->db->beginTransaction();
            $this->fail('Nested BEGIN was not rejected');
        } catch (LogicException $e) {
            $this->assertSame('A transaction is already active', $e->getMessage());
        } finally {
            $this->db->rollBack();
        }

        $this->assertSame(0, $this->countContents());
    }

    private function insertContent(string $title): int
    {
        return $this->db->query($this->db->insert('table.contents')->rows([
            'title' => $title,
            'slug' => strtolower($title),
            'created' => 1,
            'modified' => 1,
            'text' => 'body',
            'type' => 'post',
            'status' => 'publish',
        ]), \Typecho\Db::WRITE, \Typecho\Db::INSERT);
    }

    private function countContents(): int
    {
        return (int) $this->db->fetchObject($this->db->select(['COUNT(*)' => 'count'])
            ->from('table.contents'))->count;
    }
}
