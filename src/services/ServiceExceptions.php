<?php
declare(strict_types=1);

/*
 * Exceptions the services throw so callers (API endpoints, admin pages) can answer correctly
 * without knowing the service's details. Their messages are safe to show to the user.
 *
 *   InvalidArgumentException / DomainException  the request can't be done as sent (API: 422)
 *   InvalidFieldException                        same, about one form field (API: 422 + "field")
 *   NotFoundException                            the record doesn't exist for this user (API: 404)
 *   PaymentGatewayException                      PayMongo refused or couldn't be reached (API: 502)
 */

final class InvalidFieldException extends InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}

final class NotFoundException extends DomainException
{
}

final class PaymentGatewayException extends DomainException
{
}
