<?php

namespace Typecho;

/** Validate user-authored content before it reaches storage or parsers. */
class ContentValidator
{
    public const CONTENT_MAX_BYTES = 1048576;
    public const COMMENT_MAX_BYTES = 65536;
    public const TITLE_MAX_LENGTH = 150;

    /**
     * Validate article, page and comment rows.
     */
    public static function validateContent(array $rows): ?string
    {
        if (array_key_exists('title', $rows)) {
            $error = self::validateTitle($rows['title']);
            if (null !== $error) {
                return $error;
            }
        }

        if (array_key_exists('text', $rows)) {
            $error = self::validateText($rows['text'], self::CONTENT_MAX_BYTES);
            if (null !== $error) {
                return $error;
            }
        }

        if (array_key_exists('slug', $rows)) {
            return self::validateSlug($rows['slug']);
        }

        return null;
    }

    /**
     * Validate free-form text. Null remains allowed for optional content bodies.
     *
     * @param mixed $text
     */
    public static function validateText($text, int $maxBytes): ?string
    {
        if (null === $text) {
            return null;
        }

        if (!is_string($text)) {
            return '内容格式不正确';
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            return '内容必须是有效的 UTF-8 编码';
        }

        if (false !== strpos($text, "\0")) {
            return '内容不能包含 NUL 字符';
        }

        if (strlen($text) > $maxBytes) {
            return '内容超过允许大小';
        }

        return null;
    }

    /**
     * Validate a title after applying the same entity expansion used at storage.
     *
     * @param mixed $title
     */
    public static function validateTitle($title): ?string
    {
        if (null === $title) {
            return null;
        }

        if (!is_string($title)) {
            return '标题格式不正确';
        }

        $error = self::validateText($title, self::CONTENT_MAX_BYTES);
        if (null !== $error) {
            return $error;
        }

        if (mb_strlen(htmlspecialchars($title), 'UTF-8') > self::TITLE_MAX_LENGTH) {
            return '标题最多包含 ' . self::TITLE_MAX_LENGTH . ' 个字符';
        }

        return null;
    }

    /**
     * @param mixed $slug
     */
    public static function validateSlug($slug): ?string
    {
        if (null === $slug) {
            return null;
        }

        if (!is_string($slug)) {
            return '缩略名格式不正确';
        }

        return self::validateText($slug, self::CONTENT_MAX_BYTES);
    }
}
