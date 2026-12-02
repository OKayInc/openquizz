<?php

namespace Tests\Unit;

use App\Domain\Billing\AdmissionRules;
use PHPUnit\Framework\TestCase;

class AdmissionRulesTest extends TestCase
{
    public function test_free_event_can_still_require_password(): void
    {
        $rules = new AdmissionRules(paymentRequired: false, passwordRequired: true);
        $this->assertFalse($rules->permits(paymentSatisfied: true, passwordSatisfied: false));
        $this->assertTrue($rules->permits(paymentSatisfied: false, passwordSatisfied: true));
    }

    public function test_paid_password_protected_event_requires_both_gates(): void
    {
        $rules = new AdmissionRules(paymentRequired: true, passwordRequired: true);
        $this->assertFalse($rules->permits(false, false));
        $this->assertFalse($rules->permits(true, false));
        $this->assertFalse($rules->permits(false, true));
        $this->assertTrue($rules->permits(true, true));
    }

    public function test_open_free_event_does_not_require_either_gate(): void
    {
        $this->assertTrue((new AdmissionRules(false, false))->permits(false, false));
    }
}
