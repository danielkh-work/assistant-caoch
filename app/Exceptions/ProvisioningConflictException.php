<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised instead of guessing whenever provisioning hits a state this
 * integration deliberately refuses to resolve automatically - an email
 * collision with no matching Stripe customer id (the account-takeover
 * vector this was built to close), or a Stripe customer already linked to a
 * dashboard account whose role isn't head_coach. Nothing is written to the
 * database when this is thrown.
 */
class ProvisioningConflictException extends RuntimeException
{
}
