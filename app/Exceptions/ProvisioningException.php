<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A provisioning failure whose message is safe to store and show. It never carries
 * a password, hash, stack trace, or database credential.
 */
class ProvisioningException extends RuntimeException {}
