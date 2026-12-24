<?php

namespace Utils;

use Typecho\ContentGuard;

/**
 * Markdown解析
 *
 * @package Markdown
 * @copyright Copyright (c) 2014 Typecho team (http://www.typecho.org)
 * @license GNU General Public License 2.0
 */
class Markdown
{
    /**
     * convert
     *
     * @param string $text
     * @return string
     */
    public static function convert(string $text): string
    {
        static $parser;

        $escaped = static function (string $value): string {
            return htmlspecialchars(
                $value,
                ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401,
                'UTF-8'
            );
        };

        if (!mb_check_encoding($text, 'UTF-8')) {
            return $escaped($text);
        }

        if (strlen($text) > ContentGuard::MAX_TEXT_BYTES) {
            return '<p class="markdown-error">'
                . $escaped(_t('内容过大，无法渲染'))
                . '</p>';
        }

        $handler = static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        };

        set_error_handler($handler, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);

        try {
            if (empty($parser)) {
                $parser = new HyperDown();

                $parser->hook('afterParseCode', function ($html) {
                    return preg_replace("/<code class=\"([_a-z0-9-]+)\">/i", "<code class=\"lang-\\1\">", $html);
                });

                $parser->enableHtml(true);
            }

            $html = str_replace('<p><!--more--></p>', '<!--more-->', $parser->makeHtml($text));

            if (PREG_NO_ERROR !== preg_last_error()) {
                throw new \RuntimeException('markdown pcre error');
            }
        } catch (\Throwable $e) {
            // 解析器状态可能已损坏；下次重新实例化
            $parser = null;
            $html = $escaped($text);
        } finally {
            restore_error_handler();
        }

        return $html;
    }
}
