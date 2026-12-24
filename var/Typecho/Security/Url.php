<?php

namespace Typecho\Security;

/**
 * URL 安全边界：先解码 HTML 实体/百分号编码，再做协议白名单。
 *
 * 只允许 http、https、mailto（可关闭）与无协议相对地址；
 * javascript、data、vbscript、file、blob 等一律拒绝。
 *
 * @package Security
 */
class Url
{
    public const MAX_LENGTH = 2048;

    public static function sanitize(?string $url, bool $allowMailto = true): string
    {
        if (null === $url) {
            return '#';
        }

        $url = trim($url);

        if ('' === $url || !mb_check_encoding($url, 'UTF-8')) {
            return '#';
        }

        // 处理 &colon; / &#58; / &#x3a; 以及双重编码
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if ($decoded === $url) {
                break;
            }

            $url = $decoded;
        }

        if (strlen($url) > self::MAX_LENGTH || !mb_check_encoding($url, 'UTF-8')) {
            return '#';
        }

        // 控制字符（含 NUL/TAB/换行）不允许出现在 URL 中
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '#';
        }

        $probe = rawurldecode($url);
        $probe = str_replace('\\', '/', $probe);

        if (!mb_check_encoding($probe, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $probe)) {
            return '#';
        }

        // 协议检测时忽略空白，防止 "java script:" 之类变体
        $probe = preg_replace('/\s+/u', '', $probe);

        if (null === $probe) {
            return '#';
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', (string) $probe, $matches)) {
            $scheme = strtolower($matches[1]);

            if (in_array($scheme, ['http', 'https'], true)) {
                return $url;
            }

            if ($allowMailto && 'mailto' === $scheme) {
                return $url;
            }

            return '#';
        }

        return $url;
    }
}
