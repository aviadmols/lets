<?php

namespace Tests\Unit\WooCommerce;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every LETS_* constant the WordPress plugin USES is DEFINED in executable code.
 *
 * 0.67.0 shipped a define() pasted inside a file's opening docblock: PHP read it as a
 * comment, the admin menu then named an undefined constant, and every wp-admin page
 * died with a fatal error. Read with the tokenizer, so a define() inside a comment
 * does not count as defined.
 */
final class PluginConstantsTest extends TestCase
{
    // === CONSTANTS ===
    private const PLUGIN_DIR = __DIR__.'/../../../plugins/lets-payplus-woocommerce';

    private const PREFIX = '/^LETS_[A-Z0-9_]+$/';

    public function test_every_used_plugin_constant_is_defined_in_code(): void
    {
        $defined = [];
        $used = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::PLUGIN_DIR, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn ($t): bool => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            foreach ($tokens as $i => $t) {
                if (! is_array($t)) {
                    continue;
                }
                // define('LETS_X', …)
                if ($t[0] === T_STRING && strtolower($t[1]) === 'define' && ($tokens[$i + 1] ?? null) === '(' && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $defined[trim($tokens[$i + 2][1], '\'"')] = true;
                }
                // a bare LETS_X that is not a function call, a class or a member
                if ($t[0] === T_STRING && preg_match(self::PREFIX, $t[1]) === 1 && ($tokens[$i + 1] ?? null) !== '(') {
                    $prev = $tokens[$i - 1] ?? null;
                    if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CLASS, T_CONST, T_NEW], true)) {
                        continue;
                    }
                    $used[$t[1]] = $file->getFilename();
                }
            }
        }

        $missing = array_diff_key($used, $defined);

        $this->assertNotEmpty($defined);
        $this->assertSame([], $missing, 'Used but never defined (outside comments): '.json_encode($missing));
    }
}
