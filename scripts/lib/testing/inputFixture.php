<?php
/** Shared text-conversion objects and malformed containers for hermetic input fixtures. @license GPL-3.0-only */

require_once __DIR__.'/filesystem.php';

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
