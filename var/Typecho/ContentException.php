<?php

namespace Typecho;

/**
 * 内容保存边界异常：带字段名，供后台 autosave 与 Api 返回结构化错误。
 *
 * @package Content
 */
class ContentException extends Exception
{
    private string $field;

    public function __construct(string $message, string $field = '', int $code = 400)
    {
        parent::__construct($message, $code);
        $this->field = $field;
    }

    public function getField(): string
    {
        return $this->field;
    }
}
