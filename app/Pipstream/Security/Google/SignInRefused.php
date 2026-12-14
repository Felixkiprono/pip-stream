<?php

namespace App\Pipstream\Security\Google;

/**
 * Why a Google sign-in did not go through, as a short code the sign-in page explains:
 * off, expired, cancelled, failed, unverified, taken, another, suspended, password, terms.
 */
final class SignInRefused extends \RuntimeException
{
    public function __construct(public string $reason)
    {
        parent::__construct($reason);
    }
}
