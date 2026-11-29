<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Exception;

use InvalidArgumentException;

/**
 * Thrown when the mailbox configuration or the fetch options are invalid.
 */
final class ConfigurationException extends InvalidArgumentException
{
}
