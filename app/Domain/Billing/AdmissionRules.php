<?php

namespace App\Domain\Billing;

/** Independent admission gates: a free event can also require a password. */
final readonly class AdmissionRules
{
    public function __construct(public bool $paymentRequired, public bool $passwordRequired) {}

    public function permits(bool $paymentSatisfied, bool $passwordSatisfied): bool
    {
        return (! $this->paymentRequired || $paymentSatisfied)
            && (! $this->passwordRequired || $passwordSatisfied);
    }
}
