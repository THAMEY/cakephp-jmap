<?php
declare(strict_types=1);

namespace Thamey\Jmap\Mailer\Exception;

/**
 * The server rejected the credentials (HTTP 401) or denied access (HTTP 403).
 */
class AuthenticationException extends JmapException
{
}
