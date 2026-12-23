<?php

namespace App\Modules\Notifications\Exceptions;

use RuntimeException;

/**
 * The provider refused or could not take the notification right now.
 * Delivery is retried later; nothing financial depends on it.
 */
class NotificationProviderUnavailable extends RuntimeException {}
