<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Internal;

use LeKoala\Baresheet\Exception\InvalidDocumentException;
use LeKoala\Baresheet\Spread;
use XMLReader;

/**
 * XMLReader that fails loudly on truncated or corrupt XML.
 *
 * Plain XMLReader::read()/next()/readString() behave the same on parse errors
 * as on clean EOF (false, or partial data from readString), so a truncated
 * worksheet yields silent partial rows. This subclass routes libxml diagnostics
 * to the internal queue — no PHP warnings — and throws
 * InvalidDocumentException whenever the queue is non-empty.
 *
 * Internal error mode is enabled for the reader session (open → close) instead
 * of being toggled on every node operation, which removes several libxml calls
 * per XML node. Callers suspend it before yielding rows so a suspended
 * generator never leaks global libxml state across yields.
 *
 * @internal
 */
final class StrictXmlReader extends XMLReader
{
    private bool $errorsActive = false;

    private bool $previousInternalErrors = false;

    private bool $suspended = false;

    public function __construct(
        private readonly string $xmlError = 'Failed to parse XML (truncated or corrupt document)',
    ) {
    }

    /**
     * Open a staged entry or data:// URI without libxml PHP warnings.
     *
     * Declared as XMLReader: callers only drive the base API, and keeping the
     * base type preserves the reader-state invalidation static analysis
     * applies to direct read()/next() calls.
     *
     * @throws InvalidDocumentException When the stream cannot be opened.
     */
    public static function openFile(string $uri, string $xmlError, ?string $openError = null): self
    {
        $reader = new self($xmlError);
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$reader->open($uri, null, LIBXML_NONET)) {
                libxml_clear_errors();
                throw new InvalidDocumentException($openError ?? $xmlError);
            }
            libxml_clear_errors();
            $reader->previousInternalErrors = $previous;
            $reader->errorsActive = true;
            return $reader;
        } catch (\Throwable $e) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            throw $e;
        }
    }

    /** @phpstan-impure */
    public function read(): bool
    {
        $moved = parent::read();
        if ($moved === false) {
            Spread::throwOnXmlErrors($this->xmlError);
        }
        return $moved;
    }

    /** @phpstan-impure */
    public function next(?string $name = null): bool
    {
        $moved = parent::next($name);
        if ($moved === false) {
            Spread::throwOnXmlErrors($this->xmlError);
        }
        return $moved;
    }

    /** @phpstan-impure */
    public function readString(): string
    {
        // Unlike read()/next(), a corrupt tail can surface here while the outer
        // loop would otherwise continue, so queued errors are checked here.
        $value = parent::readString();
        if (libxml_get_errors() !== []) {
            Spread::throwOnXmlErrors($this->xmlError);
        }
        return $value;
    }

    /**
     * Restore the caller's libxml error mode while a generator yields a row.
     */
    public function suspendErrors(): void
    {
        if (!$this->errorsActive || $this->suspended) {
            return;
        }
        libxml_use_internal_errors($this->previousInternalErrors);
        $this->suspended = true;
    }

    /**
     * Re-enter internal error mode and discard errors queued by caller code
     * while the generator was suspended.
     */
    public function resumeErrors(): void
    {
        if (!$this->errorsActive || !$this->suspended) {
            return;
        }
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $this->suspended = false;
    }

    #[\ReturnTypeWillChange]
    public function close(): bool
    {
        if ($this->errorsActive) {
            libxml_clear_errors();
            libxml_use_internal_errors($this->previousInternalErrors);
            $this->errorsActive = false;
            $this->suspended = false;
        }
        return parent::close();
    }
}
