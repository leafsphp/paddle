<?php

namespace Leaf\Billing\Paddle;

/**
 * A request Paddle refused or did not answer.
 * The code is the HTTP status.
 */
class Exception extends \Exception
{
    protected ?string $errorCode;

    public function __construct(string $message, int $status = 0, ?string $errorCode = null)
    {
        parent::__construct($message, $status);

        $this->errorCode = $errorCode;
    }

    /**
     * The HTTP status Paddle answered with
     */
    public function status(): int
    {
        return (int) $this->getCode();
    }

    /**
     * Paddle's own error code, for example `customer_already_exists`
     */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
}
