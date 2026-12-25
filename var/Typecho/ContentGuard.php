<?php

namespace Typecho;

/**
 * 文章/页面保存前的字符与大小边界。
 *
 * 只负责拒绝不可入库或必然破坏展示的输入，不对正常中文、emoji、引号、反斜杠做过滤。
 *
 * @package Content
 */
class ContentGuard
{
    /** 正文默认上限：1 MiB（与 ContentValidator/Markdown 输入上限一致） */
    public const MAX_TEXT_BYTES = 1048576;

    /** contents.title / contents.slug 的字符上限 */
    public const MAX_TITLE_CHARS = 150;
    public const MAX_SLUG_CHARS = 150;

    /** 为修订前缀/重复后缀预留空间，基础 slug 先截到 128 字符 */
    private const MAX_SLUG_BASE_CHARS = 128;

    public static function text(?string $text, int $maxBytes = self::MAX_TEXT_BYTES): string
    {
        if (null === $text || '' === $text) {
            return '';
        }

        self::assertUtf8($text, 'text', '正文');

        if (strlen($text) > max(1, $maxBytes)) {
            throw new ContentException(
                _t('正文超过最大字节数（%d 字节）', max(1, $maxBytes)),
                'text'
            );
        }

        return $text;
    }

    /**
     * 返回已经 htmlspecialchars 的标题，长度按最终转义结果校验。
     */
    public static function title(?string $title): string
    {
        if (null === $title || '' === $title) {
            return '';
        }

        self::assertUtf8($title, 'title', '标题');

        $escaped = htmlspecialchars(
            $title,
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401,
            'UTF-8'
        );

        if (mb_strlen($escaped, 'UTF-8') > self::MAX_TITLE_CHARS) {
            throw new ContentException(
                _t('标题过长：转义后最多 %d 个字符', self::MAX_TITLE_CHARS),
                'title'
            );
        }

        return $escaped;
    }

    public static function slug(?string $slug, string $fallback = 'post'): string
    {
        $fallback = trim($fallback);
        $fallback = '' === $fallback ? 'post' : $fallback;

        if (null !== $slug && '' !== $slug) {
            self::assertUtf8($slug, 'slug', '缩略名');
        }

        $result = Common::slugName($slug, $fallback, self::MAX_SLUG_BASE_CHARS);

        if ('' === $result) {
            $result = $fallback;
        }

        if (mb_strlen($result, 'UTF-8') > self::MAX_SLUG_CHARS) {
            $result = mb_substr($result, 0, self::MAX_SLUG_CHARS, 'UTF-8');
        }

        return $result;
    }

    private static function assertUtf8(string $value, string $field, string $label): void
    {
        if (false !== strpos($value, "\0")) {
            throw new ContentException(_t('%s不能包含 NUL 字符', $label), $field);
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new ContentException(_t('%s不是合法的 UTF-8 文本', $label), $field);
        }
    }
}
