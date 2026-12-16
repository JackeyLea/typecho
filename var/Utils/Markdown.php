<?php

namespace Utils;

/**
 * Markdown解析
 *
 * @package Markdown
 * @copyright Copyright (c) 2014 Typecho team (http://www.typecho.org)
 * @license GNU General Public License 2.0
 */
class Markdown
{
    public const MAX_INPUT_BYTES = 1048576;

    /**
     * convert
     *
     * @param string $text
     * @param bool $allowHtml whether raw HTML is preserved
     * @return string
     */
    public static function convert(string $text, bool $allowHtml = true): string
    {
        if (strlen($text) > self::MAX_INPUT_BYTES
            || !mb_check_encoding($text, 'UTF-8') || false !== strpos($text, "\0")) {
            return self::escape($text);
        }

        static $parser;

        if (empty($parser)) {
            $parser = new HyperDown();

            $parser->hook('afterParseCode', function ($html) {
                return preg_replace("/<code class=\"([_a-z0-9-]+)\">/i", "<code class=\"lang-\\1\">", $html);
            });

            $parser->enableHtml(true);
        }

        $parser->enableHtml($allowHtml);

        try {
            return str_replace('<p><!--more--></p>', '<!--more-->', $parser->makeHtml($text));
        } catch (\Throwable $e) {
            return self::escape($text);
        }
    }

    /** Render malformed or excessive input as bounded plain text. */
    private static function escape(string $text): string
    {
        $text = str_replace("\0", '', $text);

        if (strlen($text) > self::MAX_INPUT_BYTES) {
            $text = substr($text, 0, self::MAX_INPUT_BYTES) . '…';
        }

        return '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
    }
}

