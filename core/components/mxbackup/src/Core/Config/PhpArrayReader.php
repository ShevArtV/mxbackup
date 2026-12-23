<?php

namespace MxBackup\Core\Config;

use RuntimeException;

/**
 * Разбор прежних файлов настроек вида `<?php return [...];` без исполнения.
 *
 * Понимает литералы, вложенные массивы, склейку строк, выбор значения (?:, ??, ? :),
 * __DIR__, __FILE__, dirname(), константы путей MODX и getenv('ИМЯ').
 * Любое другое выражение — ошибка.
 */
final class PhpArrayReader
{
    private $tokens = [];
    private $position = 0;
    private $file = '';
    private $environment = false;

    public function read($path)
    {
        $source = is_readable($path) ? file_get_contents($path) : false;
        if ($source === false) {
            throw new RuntimeException('Файл недоступен для чтения: ' . basename($path));
        }
        if (!function_exists('token_get_all')) {
            throw new RuntimeException('Для переноса настроек требуется ext-tokenizer.');
        }
        $this->file = $path;
        $this->position = 0;
        $this->environment = false;
        $this->tokens = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                $token = [0, $token];
            }
            if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                $this->tokens[] = [$token[0], $token[1]];
            }
        }
        $this->expect('return');
        $value = $this->expression();
        $this->expect(';');
        $rest = isset($this->tokens[$this->position]) ? $this->tokens[$this->position] : null;
        if (!is_array($value) || ($rest !== null && $rest[0] !== T_CLOSE_TAG)) {
            throw $this->unsupported();
        }
        return $value;
    }

    /** Значения последнего файла зависят от окружения: сохранять их за него нельзя. */
    public function usesEnvironment()
    {
        return $this->environment;
    }

    private function expression()
    {
        $value = $this->fallback();
        while ($this->accept('?')) {
            if ($this->accept(':')) {
                $next = $this->fallback();
                $value = $value ?: $next;
                continue;
            }
            $yes = $this->expression();
            $this->expect(':');
            $no = $this->fallback();
            $value = $value ? $yes : $no;
        }
        return $value;
    }

    private function fallback()
    {
        $value = $this->joined();
        if ($this->accept('??')) {
            $next = $this->fallback();
            return $value === null ? $next : $value;
        }
        return $value;
    }

    private function joined()
    {
        $value = $this->value();
        while ($this->accept('.')) {
            $next = $this->value();
            if (is_array($value) || is_array($next)) {
                throw $this->unsupported();
            }
            $value = (string) $value . (string) $next;
        }
        return $value;
    }

    private function value()
    {
        list($type, $text) = $this->next();
        if ($type === T_CONSTANT_ENCAPSED_STRING) {
            return $this->string($text);
        }
        if ($type === T_LNUMBER) {
            return intval($text, 0);
        }
        if ($type === T_DNUMBER) {
            return (float) $text;
        }
        if ($text === '-') {
            $number = $this->value();
            if (!is_int($number) && !is_float($number)) {
                throw $this->unsupported();
            }
            return -$number;
        }
        if ($type === T_DIR) {
            return dirname($this->file);
        }
        if ($type === T_FILE) {
            return $this->file;
        }
        if ($text === '(') {
            $value = $this->expression();
            $this->expect(')');
            return $value;
        }
        if ($text === '[') {
            return $this->items(']');
        }
        if ($type === T_ARRAY) {
            $this->expect('(');
            return $this->items(')');
        }
        $word = strtolower(ltrim($text, '\\'));
        $literals = ['true' => true, 'false' => false, 'null' => null];
        if (array_key_exists($word, $literals)) {
            return $literals[$word];
        }
        if ($word === 'getenv') {
            $this->expect('(');
            $name = $this->value();
            $this->expect(')');
            $this->environment = true;
            return is_string($name) ? (string) getenv($name) : '';
        }
        if ($word === 'dirname') {
            return $this->parentPath();
        }
        if (preg_match('/^MODX_[A-Z_]+_PATH$/', $text) && defined($text)) {
            return (string) constant($text);
        }
        throw $this->unsupported();
    }

    private function parentPath()
    {
        $this->expect('(');
        $path = $this->expression();
        $levels = $this->accept(',') ? $this->value() : 1;
        $this->expect(')');
        if (!is_string($path) || !is_int($levels) || $levels < 1) {
            throw $this->unsupported();
        }
        return dirname($path, $levels);
    }

    private function items($close)
    {
        $result = [];
        while (!$this->accept($close)) {
            $value = $this->expression();
            if ($this->accept('=>')) {
                if (!is_int($value) && !is_string($value)) {
                    throw $this->unsupported();
                }
                $result[$value] = $this->expression();
            } else {
                $result[] = $value;
            }
            if (!$this->accept(',')) {
                $this->expect($close);
                break;
            }
        }
        return $result;
    }

    private function string($text)
    {
        $body = substr($text, 1, -1);
        if ($text[0] === "'") {
            return preg_replace("/\\\\([\\\\'])/", '$1', $body);
        }
        // Переменных здесь нет — иначе токен был бы другим; остаются экранирования.
        return stripcslashes(str_replace('\\$', '$', $body));
    }

    private function next()
    {
        if (!isset($this->tokens[$this->position])) {
            throw $this->unsupported();
        }
        return $this->tokens[$this->position++];
    }

    private function accept($text)
    {
        if (isset($this->tokens[$this->position]) && $this->tokens[$this->position][1] === $text) {
            $this->position++;
            return true;
        }
        return false;
    }

    private function expect($text)
    {
        if (!$this->accept($text)) {
            throw $this->unsupported();
        }
    }

    private function unsupported()
    {
        $token = isset($this->tokens[$this->position]) ? $this->tokens[$this->position][1] : 'конец файла';
        return new RuntimeException('Файл настроек содержит вычисляемое выражение рядом с «' . mb_substr($token, 0, 40, 'UTF-8') . '»: перенесите его в JSON вручную.');
    }
}
