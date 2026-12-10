<?php

namespace App\Support\AccountSphere;

use RuntimeException;

class PasswordLoginFailed extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function invalidCredentials(): self
    {
        return new self(__('The login details are incorrect.'), 422);
    }

    public static function deactivated(): self
    {
        return new self(__('This account is deactivated in CodeSphere.'), 422);
    }

    public static function throttled(): self
    {
        return new self(__('Too many login attempts. Please try again in a minute.'), 429);
    }

    public static function unavailable(): self
    {
        return new self(__('CodeSphere login is currently unavailable.'), 503);
    }
}
