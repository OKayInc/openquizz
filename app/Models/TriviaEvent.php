<?php

namespace App\Models;

use App\Domain\Billing\AdmissionPrice;
use App\Domain\Billing\AdmissionRules;
use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Gameplay\AnswerMode;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Scoring\ScoreRules;
use App\Models\Concerns\HasUuidPrimaryKey;
use Carbon\CarbonImmutable;
use Database\Factories\TriviaEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
#[Hidden(['password_hash'])]
class TriviaEvent extends Model
{
    /** @use HasFactory<TriviaEventFactory> */
    use HasFactory, HasUuidPrimaryKey;

    protected $attributes = ['timezone' => 'UTC'];

    protected function casts(): array
    {
        return [
            'state' => EventState::class,
            'scheduled_at' => 'immutable_datetime',
            'visibility' => EventVisibility::class,
            'payment_required' => 'boolean',
            'check_in_open' => 'boolean',
            'refund_terms' => 'array',
            'admission_price_minor' => 'integer',
            'published_at' => 'immutable_datetime',
            'participation_mode' => ParticipationMode::class,
            'answer_mode' => AnswerMode::class,
            'correct_points' => 'integer',
            'incorrect_penalty' => 'integer',
            'question_time_limit_seconds' => 'integer',
        ];
    }

    public function localScheduledStart(): ?CarbonImmutable
    {
        return $this->scheduled_at?->setTimezone($this->timezone);
    }

    public function admissionRules(): AdmissionRules
    {
        return new AdmissionRules($this->payment_required, $this->password_hash !== null);
    }

    public function admissionPrice(): ?string
    {
        return $this->admission_price_minor === null ? null : AdmissionPrice::format($this->admission_price_minor);
    }

    public function scoreRules(): ScoreRules
    {
        return new ScoreRules($this->correct_points, $this->incorrect_penalty);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_hosts')->withTimestamps();
    }

    public function liveRounds(): HasMany
    {
        return $this->hasMany(LiveRound::class);
    }

    public function liveRounds(): HasMany
    {
        return $this->hasMany(LiveRound::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(TriviaQuestion::class);
    }

    public function questionCategories(): HasMany
    {
        return $this->hasMany(QuestionCategory::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(EventTeam::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(HostInvitation::class);
    }

    public function participantInvitations(): HasMany
    {
        return $this->hasMany(ParticipantInvitation::class);
    }
}
