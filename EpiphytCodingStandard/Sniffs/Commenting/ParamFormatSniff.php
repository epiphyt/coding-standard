<?php

namespace EpiphytCodingStandard\Sniffs\Comments;

use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Util\Tokens;

class ParamFormatSniff implements Sniff
{
    public function register()
    {
        return [T_DOC_COMMENT_STRING];
    }

    public function process(File $phpcsFile, $stackPtr)
    {
        $tokens = $phpcsFile->getTokens();
        $tabWidth = ($phpcsFile->config->tabWidth ?? 0);

        if ($tabWidth < 1) {
            $tabWidth = 4;
        }

        $tagPos = $phpcsFile->findPrevious(T_DOC_COMMENT_TAG, ($stackPtr - 1), null, false, null, true);

        if ($tagPos === false) {
            return;
        }

        if ($tokens[$tagPos]['line'] < $tokens[$stackPtr]['line']) {
            return;
        }

        $commentStart = $phpcsFile->findPrevious(T_DOC_COMMENT_OPEN_TAG, ($stackPtr - 1));

        // inline declarations are fine
        if ($tokens[$tagPos]['line'] === $tokens[$commentStart]['line']) {
            return;
        }

        // check the format
        switch ($tokens[$tagPos]['content']) {
            case '@param':
                $targetStops = $this->paramTargetStops($phpcsFile, $commentStart, $tabWidth);
                $expected = $this->buildParam($tokens[$stackPtr], $tabWidth, $targetStops);
                $separator = '';

                if ($tokens[($stackPtr - 1)]['code'] === T_DOC_COMMENT_WHITESPACE) {
                    $separator = ($tokens[($stackPtr - 1)]['orig_content'] ?? $tokens[($stackPtr - 1)]['content']);
                }
                $actual = ($tokens[$stackPtr]['orig_content'] ?? $tokens[$stackPtr]['content']);

                // @param<tab>type<tabs>$var<space>description, with the variable
                // aligned across the docblock's @param tags (up to eleven tabs).
                if ($expected === null || $separator !== "\t" || $actual !== $expected) {
                    $message = 'Invalid parameter format. Properties must be separated by type and parameter must contain a description.';
                    $this->fixOrError($phpcsFile, $stackPtr, $tagPos, $message, $expected);
                }
            break;

            case '@return':
                $content = $phpcsFile->getTokensAsString($tagPos, 3, true);

                // @return<tab>type<space>description
                if (!\preg_match('/^@return\t+\S+ \S/', $content)) {
                    $message = 'Invalid parameter format. A tab must follow the @return with a type and a description separated by a single space.';
                    $this->fixOrError($phpcsFile, $stackPtr, $tagPos, $message, $this->buildReturn($tokens[$stackPtr]));
                }
            break;

            case '@var':
                // Only class properties need two tabs after the @var and the type
                // and description separated by a single space; e.g. variables
                // inside methods don't.
                if (!$this->isPropertyComment($phpcsFile, $commentStart)) {
                    $this->checkDefault($phpcsFile, $stackPtr, $tagPos);
                    break;
                }

                $expected = $this->buildPropertyVar($tokens[$stackPtr]);
                $separator = '';

                if ($tokens[($stackPtr - 1)]['code'] === T_DOC_COMMENT_WHITESPACE) {
                    $separator = ($tokens[($stackPtr - 1)]['orig_content'] ?? $tokens[($stackPtr - 1)]['content']);
                }
                $actual = \rtrim(($tokens[$stackPtr]['orig_content'] ?? $tokens[$stackPtr]['content']));

                // @var<tab><tab>type<space>description
                if ($expected === null || $separator !== "\t\t" || $actual !== $expected) {
                    $message = 'Invalid property @var format. Two tabs must follow the @var and a single space must separate the type from the description.';
                    $this->fixOrError($phpcsFile, $stackPtr, $tagPos, $message, $expected, 'InvalidPropertyVarFormat', "\t\t");
                }
            break;

            default:
                $this->checkDefault($phpcsFile, $stackPtr, $tagPos);
            break;
        }
    }

    /**
     * Check any tag without a specific format, which only requires a tab
     * followed by some content.
     */
    private function checkDefault(File $phpcsFile, $stackPtr, $tagPos)
    {
        $tokens = $phpcsFile->getTokens();
        $content = $phpcsFile->getTokensAsString($tagPos, 3, true);

        // @command<tab>content
        if (!\preg_match('/^' . \preg_quote($tokens[$tagPos]['content'], '/') . '\t+\S/', $content)) {
            $message = 'Invalid parameter format. A tab must follow the @command.';
            $this->fixOrError($phpcsFile, $stackPtr, $tagPos, $message, $this->buildDefault($tokens[$stackPtr]));
        }
    }

    /**
     * Whether the docblock documents a class property, i.e. the next code
     * after it (skipping attributes, modifiers and the type declaration) is a
     * variable declared directly in a class, trait, interface or enum, or a
     * promoted constructor property.
     */
    private function isPropertyComment(File $phpcsFile, $commentStart)
    {
        $tokens = $phpcsFile->getTokens();
        $closer = ($tokens[$commentStart]['comment_closer'] ?? null);

        if ($closer === null) {
            return false;
        }

        $modifiers = [
            T_PUBLIC,
            T_PROTECTED,
            T_PRIVATE,
            T_VAR,
            T_STATIC,
            T_READONLY,
            T_FINAL,
            T_ABSTRACT,
        ];

        // Asymmetric visibility (PHP 8.4) is only known to newer PHPCS versions.
        foreach (['T_PUBLIC_SET', 'T_PROTECTED_SET', 'T_PRIVATE_SET'] as $constant) {
            if (\defined($constant)) {
                $modifiers[] = \constant($constant);
            }
        }

        $modifiers = \array_flip($modifiers);
        $typeTokens = \array_flip([
            T_STRING,
            T_NS_SEPARATOR,
            T_NAME_QUALIFIED,
            T_NAME_FULLY_QUALIFIED,
            T_NAME_RELATIVE,
            T_NULLABLE,
            T_TYPE_UNION,
            T_TYPE_INTERSECTION,
            T_TYPE_OPEN_PARENTHESIS,
            T_TYPE_CLOSE_PARENTHESIS,
            T_ARRAY,
            T_CALLABLE,
            T_SELF,
            T_PARENT,
            T_NULL,
            T_FALSE,
            T_TRUE,
        ]);
        $hasModifier = false;

        for ($i = ($closer + 1); $i < $phpcsFile->numTokens; $i++) {
            $code = $tokens[$i]['code'];

            if ($code === T_ATTRIBUTE && isset($tokens[$i]['attribute_closer'])) {
                $i = $tokens[$i]['attribute_closer'];

                continue;
            }

            if (isset($modifiers[$code])) {
                $hasModifier = true;

                continue;
            }

            if (!isset(Tokens::$emptyTokens[$code]) && !isset($typeTokens[$code])) {
                break;
            }
        }

        if (!isset($tokens[$i]) || $tokens[$i]['code'] !== T_VARIABLE || empty($tokens[$i]['conditions'])) {
            return false;
        }

        // A variable within parentheses is a function parameter, which is only
        // a property if it is promoted in the constructor.
        if (!empty($tokens[$i]['nested_parenthesis']) && !$hasModifier) {
            return false;
        }

        $conditions = $tokens[$i]['conditions'];

        return isset(Tokens::$ooScopeTokens[\end($conditions)]);
    }

    /**
     * Build the corrected string content for an @var tag of a class property:
     * the type and the description (if any), separated by a single space.
     *
     * The type ends at the first whitespace outside of brackets, so types like
     * array<string, int> or array{foo: int} are kept intact. Whitespace around
     * union and intersection separators as well as after a colon (e.g. the
     * return type of callable(): void) is considered part of the type, too.
     */
    private function buildPropertyVar(array $stringToken)
    {
        $value = \trim(($stringToken['orig_content'] ?? $stringToken['content']));

        if ($value === '') {
            return null;
        }

        $depth = 0;
        $length = \strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if (\strpos('<({[', $char) !== false) {
                $depth++;

                continue;
            }

            if (\strpos('>)}]', $char) !== false) {
                $depth = \max(0, ($depth - 1));

                continue;
            }

            if ($depth > 0 || ($char !== ' ' && $char !== "\t")) {
                continue;
            }

            $type = \rtrim(\substr($value, 0, $i));
            $description = \ltrim(\substr($value, $i));

            if (\in_array(\substr($type, -1), [':', '|', '&'], true) || \in_array($description[0], ['|', '&'], true)) {
                continue;
            }

            return $type . ' ' . $description;
        }

        return $value;
    }

    /**
     * Parse an @param value into [full, type, variable, description].
     *
     * The value is anchored on the variable so a type may contain internal
     * spaces (e.g. array<string, int>). The variable may be passed by reference
     * (&$var) or variadic (...$var). Returns null when the value cannot be
     * safely reconstructed (e.g. a missing variable or description, which we
     * cannot invent, or a tab inside the type that the fix would mistake for a
     * separator).
     */
    private function parseParam(array $stringToken)
    {
        $value = \trim(($stringToken['orig_content'] ?? $stringToken['content']));

        // type (anything up to the variable), the $variable and a description.
        if (!\preg_match('/^(\S.*?)\s+(&?(?:\.\.\.)?\$\w+)\s+(\S.*)$/', $value, $matches)) {
            return null;
        }

        // A tab in the type would be mistaken for a separator after the fix.
        if (\strpos($matches[1], "\t") !== false) {
            return null;
        }

        return $matches;
    }

    /**
     * Determine the tab stop the variables of a docblock's parameter tags should
     * align to. Each type occupies whole tab stops; the target is one stop past
     * the widest type, so the widest type gets a single separating tab and the
     * narrower ones pad up to the same column. The minimum is two stops, so short
     * types (int) always reach two stops while wider types still need only one
     * tab. The padding between a type and its variable is limited to eleven
     * tabs: a type that would push the narrowest type past that limit is ignored
     * here. It does not raise the target (the rest align to the widest remaining
     * type) and keeps a single tab of its own, sticking out past the column.
     */
    private function paramTargetStops(File $phpcsFile, $commentStart, $tabWidth)
    {
        $tokens = $phpcsFile->getTokens();
        $closer = ($tokens[$commentStart]['comment_closer'] ?? null);

        // At least two stops, so a type narrower than a tab stop (e.g. int) still
        // gets two tabs. Wider types span a stop already and reach the second one
        // with a single tab, so this minimum never adds a tab to them.
        if ($closer === null) {
            return 2;
        }

        $candidates = [];

        for ($i = ($commentStart + 1); $i < $closer; $i++) {
            if ($tokens[$i]['code'] !== T_DOC_COMMENT_TAG || $tokens[$i]['content'] !== '@param') {
                continue;
            }

            $stringPos = $phpcsFile->findNext(T_DOC_COMMENT_STRING, ($i + 1), $closer);

            if ($stringPos === false || $tokens[$stringPos]['line'] !== $tokens[$i]['line']) {
                continue;
            }

            $matches = $this->parseParam($tokens[$stringPos]);

            if ($matches === null) {
                continue;
            }

            // The number of whole tab stops the type occupies.
            $candidates[] = \intdiv(\strlen($matches[1]), $tabWidth);
        }

        $stops = 2;

        if ($candidates === []) {
            return $stops;
        }

        // The narrowest type needs the most tabs to reach the target, so it
        // limits how far the target may move away from the types.
        $maxStops = (\min($candidates) + 11);

        foreach ($candidates as $candidate) {
            // Over-wide types are ignored: they keep a single tab and the others
            // align to the widest type that needs at most eleven tabs of padding.
            if (($candidate + 1) > $maxStops) {
                continue;
            }

            $stops = \max($stops, ($candidate + 1));
        }

        return $stops;
    }

    /**
     * Build the corrected string content for an @param tag, padding the type
     * with tabs so the variable lands on the shared target tab stop.
     */
    private function buildParam(array $stringToken, $tabWidth, $targetStops)
    {
        $matches = $this->parseParam($stringToken);

        if ($matches === null) {
            return null;
        }

        $tabs = ($targetStops - \intdiv(\strlen($matches[1]), $tabWidth));

        if ($tabs < 1) {
            $tabs = 1;
        }

        return $matches[1] . \str_repeat("\t", $tabs) . $matches[2] . ' ' . $matches[3];
    }

    /**
     * Build the corrected string content for an @return tag.
     */
    private function buildReturn(array $stringToken)
    {
        $value = \trim(($stringToken['orig_content'] ?? $stringToken['content']));

        // type (no whitespace) and a description.
        if (!\preg_match('/^(\S+)\s+(\S.*)$/', $value, $matches)) {
            return null;
        }

        return $matches[1] . ' ' . $matches[2];
    }

    /**
     * Build the corrected string content for any other tag.
     *
     * These only require a tab followed by some content, so the existing
     * content is reused verbatim (just trimmed of stray leading whitespace).
     */
    private function buildDefault(array $stringToken)
    {
        $value = \ltrim(($stringToken['orig_content'] ?? $stringToken['content']));

        if ($value === '') {
            return null;
        }

        return $value;
    }

    /**
     * Add a fixable error when a corrected value is available, otherwise a
     * plain error. The fix normalises the separator after the tag (a single tab
     * by default) and rewrites the value token with the rebuilt content.
     */
    private function fixOrError(File $phpcsFile, $stackPtr, $tagPos, $message, $fixedValue, $code = 'InvalidFormat', $separator = "\t")
    {
        $tokens = $phpcsFile->getTokens();
        $wsPos = ($stackPtr - 1);

        // We can only fix the canonical "tag, whitespace, value" layout.
        $fixable = false;

        if (
            $fixedValue !== null
            && $wsPos > $tagPos
            && $tokens[$wsPos]['code'] === T_DOC_COMMENT_WHITESPACE
        ) {
            $fixable = true;
        }

        if (!$fixable) {
            $phpcsFile->addError($message, $tagPos, $code);

            return;
        }

        $fix = $phpcsFile->addFixableError($message, $tagPos, $code);

        if ($fix) {
            $phpcsFile->fixer->beginChangeset();
            $phpcsFile->fixer->replaceToken($wsPos, $separator);
            $phpcsFile->fixer->replaceToken($stackPtr, $fixedValue);
            $phpcsFile->fixer->endChangeset();
        }
    }
}
