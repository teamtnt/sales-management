<?php

namespace Teamtnt\SalesManagement\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeadActivity extends Model
{
    use HasFactory;

    const ACTIVITY_TYPE_CALL = 'Call';

    const CALL_OUTCOME_SUCCESS = 'Telefonat erfolgreich';

    const CALL_OUTCOME_FAILED = 'Telefonat nicht erfolgreich';

    protected $table;

    protected $guarded = ['id'];

    protected $casts = [
        'is_done' => 'boolean',
        'created_at' => 'datetime',
        'start_date' => 'datetime',
        'end_date' => 'datetime'
    ];

    public function __construct(array $attributes = [])
    {
        $this->table = config('sales-management.tablePrefix') . 'lead_activities';
        parent::__construct($attributes);
    }

    public function user()
    {
        return $this->belongsTo(config('sales-management.userModel'), 'created_by', 'id');
    }

    public static function getDistinctTypes()
    {
        return self::select('type')->distinct()->pluck('type')->all();
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * Whether this activity represents a completed, successful phone call.
     */
    public function isSuccessfulCall(): bool
    {
        return $this->type === self::ACTIVITY_TYPE_CALL
            && (bool) $this->is_done
            && str_starts_with((string) $this->description, self::CALL_OUTCOME_SUCCESS);
    }

    /**
     * Whether this activity represents a completed, unsuccessful phone call attempt.
     */
    public function isFailedCall(): bool
    {
        return $this->type === self::ACTIVITY_TYPE_CALL
            && (bool) $this->is_done
            && str_starts_with((string) $this->description, self::CALL_OUTCOME_FAILED);
    }

    /**
     * Whether this activity represents any completed phone call attempt.
     */
    public function isCallAttempt(): bool
    {
        return $this->isSuccessfulCall() || $this->isFailedCall();
    }

    /**
     * Classify a completed Call activity outcome as 'success', 'failed', or null.
     */
    public function callOutcome(): ?string
    {
        if ($this->isSuccessfulCall()) {
            return 'success';
        }

        if ($this->isFailedCall()) {
            return 'failed';
        }

        return null;
    }

    /**
     * Extract any optional user note appended after the standard call outcome prefix.
     */
    public function callNote(): ?string
    {
        $description = trim((string) $this->description);
        if ($description === '') {
            return null;
        }

        foreach ([self::CALL_OUTCOME_SUCCESS, self::CALL_OUTCOME_FAILED] as $prefix) {
            if ($description === $prefix) {
                return null;
            }
            if (str_starts_with($description, $prefix.':')) {
                $note = trim(substr($description, strlen($prefix) + 1));

                return $note !== '' ? $note : null;
            }
        }

        return $description;
    }

    public function scopeCompletedCalls($query)
    {
        return $query->where('type', self::ACTIVITY_TYPE_CALL)
            ->where('is_done', true)
            ->where(function ($q) {
                $q->where('description', 'like', self::CALL_OUTCOME_SUCCESS.'%')
                    ->orWhere('description', 'like', self::CALL_OUTCOME_FAILED.'%');
            });
    }

    public function scopeOpenCallbacks($query)
    {
        return $query->where('type', self::ACTIVITY_TYPE_CALL)
            ->where(function ($q) {
                $q->where('is_done', false)->orWhereNull('is_done');
            })
            ->whereNotNull('start_date');
    }
}
