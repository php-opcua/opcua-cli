<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

/**
 * Turns the names of an OPC UA specification into names that PHP accepts.
 */
final class PhpName
{
    /** Keywords and type names of PHP, and the classes that the generated files import. */
    private const RESERVED = [
        'abstract', 'and', 'array', 'as', 'bool', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const',
        'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor',
        'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends', 'false', 'final', 'finally',
        'float', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements', 'include', 'include_once',
        'instanceof', 'insteadof', 'int', 'interface', 'isset', 'iterable', 'list', 'match', 'mixed', 'namespace',
        'never', 'new', 'null', 'object', 'or', 'parent', 'print', 'private', 'protected', 'public', 'readonly',
        'require', 'require_once', 'return', 'self', 'static', 'string', 'switch', 'throw', 'trait', 'true', 'try',
        'unset', 'use', 'var', 'void', 'while', 'xor', 'yield',
        'binarydecoder', 'binaryencoder', 'datavalue', 'datetimeimmutable', 'encodingexception', 'extensionobject',
        'extensionobjectcodec', 'localizedtext', 'nodeid', 'qualifiedname', 'variant',
    ];

    /**
     * @param string $name
     * @return string
     */
    public static function forClass(string $name): string
    {
        $name = self::identifier($name);

        return in_array(strtolower($name), self::RESERVED, true) ? $name . '_' : $name;
    }

    /**
     * @param string $name
     * @return string
     */
    public static function forConstant(string $name): string
    {
        $name = self::identifier($name);

        return strtolower($name) === 'class' ? $name . '_' : $name;
    }

    /**
     * @param string $name
     * @return string
     */
    public static function forProperty(string $name): string
    {
        $name = self::identifier($name);

        return $name === 'this' ? '_this' : $name;
    }

    private static function identifier(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name) ?? '';

        return $name === '' || is_numeric($name[0]) ? '_' . $name : $name;
    }
}
