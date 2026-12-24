<?php

namespace Typecho\Security;

/**
 * 服务端 HTML 标签/属性白名单。
 *
 * 用于文章/页面最终渲染内容；Markdown 生成的常见标签会被保留，
 * script/style/iframe/svg/事件属性/危险 URL 会被移除。
 *
 * @package Security
 */
class HtmlSanitizer
{
    private const ALLOWED_TAGS = [
        'a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'cite', 'code', 'col', 'colgroup',
        'dd', 'del', 'details', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'li',
        'mark', 'ol', 'p', 'pre', 'q', 's', 'small', 'span', 'strong', 'sub', 'summary',
        'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'u', 'ul', 'var',
    ];

    /** 整段删除，避免 script/style/svg 等带内容执行 */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
        'textarea', 'select', 'option', 'optgroup', 'link', 'meta', 'base', 'svg', 'math',
        'template', 'noscript', 'audio', 'video', 'source', 'track', 'canvas',
    ];

    private const COMMON_ATTRS = ['class', 'id', 'title', 'lang', 'dir'];

    private const TAG_ATTRS = [
        'a'          => ['href', 'target', 'rel', 'name'],
        'img'        => ['src', 'alt', 'width', 'height', 'loading'],
        'blockquote' => ['cite'],
        'q'          => ['cite'],
        'del'        => ['cite', 'datetime'],
        'ins'        => ['cite', 'datetime'],
        'time'       => ['datetime'],
        'details'    => ['open'],
        'ol'         => ['start', 'type', 'reversed'],
        'li'         => ['value'],
        'table'      => ['summary', 'border', 'cellpadding', 'cellspacing', 'width'],
        'col'        => ['span', 'width'],
        'colgroup'   => ['span', 'width'],
        'tr'         => ['align', 'valign'],
        'td'         => ['colspan', 'rowspan', 'align', 'valign'],
        'th'         => ['colspan', 'rowspan', 'align', 'valign', 'scope'],
    ];

    public static function sanitize(?string $html): string
    {
        if (null === $html || '' === $html) {
            return '';
        }

        if (!mb_check_encoding($html, 'UTF-8')) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $wrapped = '<div id="__typecho_sanitize__">' . $html . '</div>';
        $loaded = $dom->loadHTML(
            '<?xml encoding="UTF-8">' . $wrapped,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
        }

        $root = null;

        foreach ($dom->getElementsByTagName('div') as $div) {
            if ('__typecho_sanitize__' === $div->getAttribute('id')) {
                $root = $div;
                break;
            }
        }

        if (null === $root) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
        }

        self::walk($root);

        $result = '';

        foreach ($root->childNodes as $child) {
            $result .= $dom->saveHTML($child);
        }

        return $result;
    }

    private static function walk(\DOMNode $node): void
    {
        $children = [];

        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof \DOMComment) {
                // 保留 <!--more-->，其余注释移除
                if ('more' !== trim($child->data)) {
                    $node->removeChild($child);
                }
                continue;
            }

            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_TAGS, true)) {
                $node->removeChild($child);
                continue;
            }

            self::walk($child);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            self::sanitizeAttributes($child, $tag);
        }
    }

    private static function sanitizeAttributes(\DOMElement $element, string $tag): void
    {
        $allowed = array_merge(self::COMMON_ATTRS, self::TAG_ATTRS[$tag] ?? []);
        $attributes = [];

        foreach ($element->attributes as $attribute) {
            $attributes[] = $attribute;
        }

        foreach ($attributes as $attribute) {
            $name = strtolower($attribute->name);

            if (0 === strpos($name, 'on') || !in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->name);
                continue;
            }

            if ('href' === $name || 'src' === $name) {
                $value = Url::sanitize($attribute->value, 'href' === $name);

                if ('#' === $value) {
                    $element->removeAttribute($attribute->name);
                } else {
                    $element->setAttribute($attribute->name, $value);
                }
                continue;
            }

            if ('target' === $name && '_blank' === $attribute->value) {
                $element->setAttribute('rel', 'noopener noreferrer');
                continue;
            }

            if ('target' === $name && '_self' !== $attribute->value) {
                $element->removeAttribute($attribute->name);
            }
        }
    }
}
