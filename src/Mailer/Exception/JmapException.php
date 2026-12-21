<?php
declare(strict_types=1);

namespace Thamey\Jmap\Mailer\Exception;

use Cake\Core\Exception\CakeException;
use Throwable;

/**
 * Base class for all failures while talking to a JMAP server.
 *
 * The exception code carries the HTTP status code when the failure was caused by one.
 */
class JmapException extends CakeException
{
    /**
     * @param string $message Error message, never containing credentials or mail content.
     * @param int|null $code HTTP status code, if any.
     * @param \Throwable|null $previous Previous exception.
     * @param string|null $jmapType JMAP error type (e.g. `forbiddenFrom`), if reported by the server.
     */
    public function __construct(
        string $message = '',
        ?int $code = null,
        ?Throwable $previous = null,
        protected readonly ?string $jmapType = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * JMAP error type reported by the server, if any.
     *
     * @return string|null
     */
    public function getJmapType(): ?string
    {
        return $this->jmapType;
    }
}
