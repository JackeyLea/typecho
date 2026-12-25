<?php
use Typecho\Db;

final class QueryParameterTest extends SqliteTestCase
{
    public function testRowValuesAreOnlyQuotedDuringFinalPreparation(): void
    {
        $query = $this->db->update('table.contents')
            ->rows(['title' => '#param:0#', 'text' => 'before #param:1# after'])
            ->where('cid = ?', 7);
        $sql = (string) $query;

        $this->assertStringNotContainsString('before', $sql);
        $this->assertStringContainsString('#param:0#', $sql);
        $this->assertStringContainsString('#param:1#', $sql);
        $this->assertStringContainsString('#param:2#', $sql);

        $prepared = $query->prepare($sql);
        $this->assertStringContainsString("'#param:0#'", $prepared);
        $this->assertStringContainsString("'before #param:1# after'", $prepared);
        $this->assertStringContainsString("'7'", $prepared);
    }

    public function testMarkerTextRoundTripsThroughInsertAndUpdate(): void
    {
        $input = "before #param:0# and #param:1# with ' quotes and \\ slashes";
        $cid = $this->db->query($this->db->insert('table.contents')->rows([
            'title' => '#param:0#',
            'slug' => 'marker-test',
            'created' => time(),
            'modified' => time(),
            'text' => $input,
            'type' => 'post',
            'status' => 'publish',
        ]), Db::WRITE, Db::INSERT);

        $this->assertGreaterThan(0, $cid);
        $row = $this->fetchContent($cid);
        $this->assertSame('#param:0#', $row['title']);
        $this->assertSame($input, $row['text']);

        $updated = "updated #param:0# #param:1# #param:999# with ' quotes and \\ slashes";
        $this->db->query($this->db->update('table.contents')->rows([
            'title' => '#param:0#',
            'text' => $updated,
        ])->where('cid = ?', $cid), Db::WRITE);

        $row = $this->fetchContent($cid);
        $this->assertSame('#param:0#', $row['title']);
        $this->assertSame($updated, $row['text']);
    }

    public function testMultipleMarkerValuesKeepTheirOwnParameterPositions(): void
    {
        $cid = $this->db->query($this->db->insert('table.contents')->rows([
            'title' => 'first #param:0#',
            'slug' => 'marker-order',
            'created' => 1,
            'modified' => 1,
            'text' => 'second #param:1#',
            'type' => 'post',
            'status' => 'publish',
        ]), Db::WRITE, Db::INSERT);

        $this->db->query($this->db->update('table.contents')->rows([
            'title' => 'third #param:2#',
            'text' => 'fourth #param:3#',
        ])->where('cid = ? AND slug = ?', $cid, 'marker-order'), Db::WRITE);

        $row = $this->fetchContent($cid);
        $this->assertSame('third #param:2#', $row['title']);
        $this->assertSame('fourth #param:3#', $row['text']);
    }

    public function testNullRowsAndOrdinaryWritesRemainCompatible(): void
    {
        $cid = $this->db->query($this->db->insert('table.contents')->rows([
            'title' => null,
            'slug' => 'null-title',
            'created' => 1,
            'modified' => 1,
            'text' => null,
            'type' => 'post',
            'status' => 'publish',
        ]), Db::WRITE, Db::INSERT);

        $row = $this->fetchContent($cid);
        $this->assertNull($row['title']);
        $this->assertNull($row['text']);

        $this->db->query($this->db->update('table.contents')
            ->rows(['title' => 'ordinary', 'text' => 'body'])
            ->where('cid = ?', $cid), Db::WRITE);
        $row = $this->fetchContent($cid);
        $this->assertSame('ordinary', $row['title']);
        $this->assertSame('body', $row['text']);
    }

    private function fetchContent(int $cid): array
    {
        return $this->db->fetchRow($this->db->select()->from('table.contents')->where('cid = ?', $cid));
    }
}
