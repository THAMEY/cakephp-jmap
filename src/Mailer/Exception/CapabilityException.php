<?php
declare(strict_types=1);

namespace Thamey\Jmap\Mailer\Exception;

/**
 * The server or account lacks something required for sending (capability, account, mailbox).
 */
class CapabilityException extends JmapException
{
}
