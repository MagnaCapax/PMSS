<?php
/** Shared malformed bytes, metadata, text objects and containers for hermetic input fixtures. @license GPL-3.0-only */

require_once __DIR__.'/filesystem.php';

/** Build in-memory iterator shims in the caller's namespace, retaining its imports and observation code. */
function pmssTestingDirectoryIteratorSource(string $entries, string $open = '', string $wrap = ''): string
{
    return str_replace(['@open@', '@entries@', '@wrap@'], [$open, $entries, $wrap], <<<'PHP'
class FilesystemIterator { const SKIP_DOTS = \FilesystemIterator::SKIP_DOTS; }
class RecursiveDirectoryIterator extends \ArrayIterator {
    public function __construct($path, $flags) {
        @open@
        parent::__construct(@entries@);
    }
}
class RecursiveIteratorIterator extends \IteratorIterator {
    const LEAVES_ONLY = \RecursiveIteratorIterator::LEAVES_ONLY;
    const CATCH_GET_CHILD = \RecursiveIteratorIterator::CATCH_GET_CHILD;
    public function __construct($iterator, $mode, $flags) {
        @wrap@
        parent::__construct($iterator);
    }
}
PHP
    );
}

/** Yield ordered one-field substitutions without converting objects, resources or malformed values. */
function pmssTestingFieldMutations(array $baseline, array $fields, array $values): \Generator
{
    foreach ($fields as $field) {
        foreach ($values as $value) yield [$field, array_replace($baseline, [$field => $value])];
    }
}

/** Yield NUL corruption at every byte boundary, including both ends, keyed by insertion offset. */
function pmssTestingNulInsertions(string $value): \Generator
{
    for ($offset = 0; $offset <= strlen($value); ++$offset) yield $offset => substr($value, 0, $offset)."\0".substr($value, $offset);
}

/** Build path snapshots; callers retain file-type modes and the original metadata source. */
function pmssTestingFileMetadataSnapshot(array $metadata, string $case, array $types, string $unavailable = 'missing')
{
    if ($case === $unavailable) return false;
    if ($case === 'empty-metadata') return [];
    if ($case === 'hardlink') $metadata['nlink'] = 2;
    if (isset($types[$case])) $metadata['mode'] = $types[$case];
    return $metadata;
}

/** Change opened-file identity; substitution fields and unavailable-case names stay caller-owned. */
function pmssTestingFileMetadataOpened(array $metadata, string $case, array $substitution, ?string $unavailable = 'stat-failed')
{
    if ($case === $unavailable) return false;
    if ($case === 'inode-changed') ++$metadata['ino'];
    if ($case === 'device-changed') ++$metadata['dev'];
    return $case === 'fifo-substituted' ? array_replace($metadata, $substitution) : $metadata;
}

/** Return a closed stream so malformed-resource fixtures share the same construction. */
function pmssTestingClosedMemoryStreamCreate() { $stream = pmssTestingMemoryStreamCreate(); \fclose($stream); return $stream; }

/** Build invalid stream inputs; retain the live context for caller-owned non-consumption checks. */
function pmssTestingInvalidStreamValues(&$context, array $scalars = [null, false, 0, '']): array
{
    return array_merge($scalars, [[], new \stdClass(), pmssTestingClosedMemoryStreamCreate(),
        $context = stream_context_create()]);
}

/** Count conversion attempts and return text or throw the caller's original fault. */
function pmssTestingStringableValue(string $text, ?\Throwable $failure = null)
{
    return new class($text, $failure) {
        public $calls = 0;
        private $text;
        private $failure;

        public function __construct(string $text, ?\Throwable $failure)
        {
            $this->text = $text;
            $this->failure = $failure;
        }

        public function __toString(): string
        {
            ++$this->calls;
            if ($this->failure !== null) throw $this->failure;
            return $this->text;
        }
    };
}

/** Build named non-scalar text inputs; the caller owns closing the returned live stream. */
function pmssTestingTextContainerValues(string $text, &$stream, string $message): array
{
    $closed = pmssTestingClosedMemoryStreamCreate();
    return [
        'empty' => [], 'list' => [$text], 'object' => new \stdClass(),
        // Plausible text and both throwable families detect accidental conversion hooks.
        'stringable' => pmssTestingStringableValue($text),
        'exception' => pmssTestingStringableValue($text, new \RuntimeException($message)),
        'error' => pmssTestingStringableValue($text, new \Error($message)),
        'incomplete' => unserialize('O:8:"stdClass":0:{}', ['allowed_classes' => false]),
        'stream' => $stream = pmssTestingMemoryStreamCreate(), 'closed' => $closed,
    ];
}

/** Own text-container inputs through observation, recording non-consumption before native cleanup. */
function pmssTestingTextContainerCapture(string $text, callable $operation, string $message = 'conversion fault'): array
{
    $values = pmssTestingTextContainerValues($text, $stream, $message);
    try {
        $result = $operation($values, $stream);
        $stillOpen = is_resource($stream);
    } finally {
        \fclose($stream);
    }
    return [$result, $stillOpen, is_resource($values['closed']),
        $values['stringable']->calls, $values['exception']->calls, $values['error']->calls];
}
