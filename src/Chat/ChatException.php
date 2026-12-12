<?php

namespace Hibira\Laravel\Chat;

use RuntimeException;

/**
 * A Chat API call that failed. getCode() is the HTTP status (0 when Hibira
 * did not answer).
 */
class ChatException extends RuntimeException
{
}
