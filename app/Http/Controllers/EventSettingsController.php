<?php

namespace App\Http\Controllers;

use App\Domain\Billing\AdmissionPrice;
use App\Domain\Billing\RefundPolicy;
use App\Domain\Billing\RefundTermsInput;
use App\Domain\Events\ConfigureEvent;
use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Gameplay\AnswerMode;
use App\Domain\Participants\ParticipationMode;
use App\Models\TriviaEvent;
use Closure;
use DateTimeZone;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EventSettingsController extends Controller
{
    public function edit(TriviaEvent $event): View
    {
        Gate::authorize('manage', $event);
        abort_unless($event->state === EventState::Draft, 422);

        return view('events.settings', [
            'event' => $event,
            'timezones' => DateTimeZone::listIdentifiers(),
            'refundForm' => RefundTermsInput::forForm($event->refund_terms),
        ]);
    }

    public function update(Request $request, TriviaEvent $event, ConfigureEvent $configure): RedirectResponse
    {
        Gate::authorize('manage', $event);
        $settings = $request->validate([
            'description' => ['nullable', 'string', 'max:10000'],
            'timezone' => ['sometimes', 'required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'scheduled_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'scheduled_occurrence' => ['nullable', 'string', Rule::in(['first', 'second'])],
            'visibility' => ['required', Rule::enum(EventVisibility::class)],
            'payment_required' => ['required', 'boolean'],
            'admission_price' => ['nullable', 'string', 'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/', 'numeric', 'min:0.01', 'max:999999.99'],
            'admission_currency' => ['nullable', Rule::in(AdmissionPrice::CURRENCIES)],
            'refund_policy' => ['nullable', Rule::enum(RefundPolicy::class)],
            'password_required' => ['required', 'boolean'],
            'password' => [
                'nullable', 'string', 'min:8', 'max:72', 'prohibited_if:password_required,0',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('The event password must not exceed 72 bytes.');
                    }
                },
            ],
            'participation_mode' => ['required', Rule::enum(ParticipationMode::class)],
            'answer_mode' => ['required', Rule::enum(AnswerMode::class)],
            'scoring_mode' => ['sometimes', 'required', Rule::in(['all', 'first'])],
            'team_answer_mode' => ['sometimes', 'required', Rule::in(['any', 'captain'])],
            'allow_ties' => ['sometimes', 'required', 'boolean'],
            'speaking_seconds' => ['sometimes', 'required', 'integer', 'min:1', 'max:3600'],
            'correct_points' => ['required', 'integer', 'min:1', 'max:999999'],
            'incorrect_penalty' => ['required', 'integer', 'gt:correct_points', 'max:1000000'],
            'question_time_limit_seconds' => ['required', 'integer', 'min:1', 'max:3600'],
        ]);

        if ($settings['payment_required'] && ($settings['refund_policy'] ?? null) === RefundPolicy::Custom->value) {
            $settings['refund_terms'] = RefundTermsInput::parse($request->only('refund_base_percent', 'refund_tiers'));
        }
        $configure->update($request->user(), $event, $settings);

        return redirect()->route('events.settings.edit', $event)->with('status', 'Event settings saved.');
    }
}
