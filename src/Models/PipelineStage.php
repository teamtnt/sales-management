<?php

namespace Teamtnt\SalesManagement\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PipelineStage extends Model
{
    use HasFactory;

    protected $table;

    protected $fillable = [
        'pipeline_id',
        'name',
        'description',
        'color',
        'properties'
    ];

    protected $casts = [
        'properties' => 'array'
    ];

    public function __construct(array $attributes = [])
    {
        $this->table = config('sales-management.tablePrefix').'pipeline_stages';
        parent::__construct($attributes);
    }

    /**
     * Determine whether this pipeline stage is marked as a Phone Call stage.
     */
    public function isPhoneCallStage(): bool
    {
        $val = $this->properties['phone_call'] ?? null;

        return $val == 1 || $val === true || $val === 'on';
    }

    /**
     * Return all pipeline stage IDs configured as Phone Call stages.
     *
     * @return array<int, int>
     */
    public static function phoneCallStageIds(): array
    {
        return self::query()
            ->whereNotNull('properties')
            ->get(['id', 'properties'])
            ->filter(fn (self $stage) => $stage->isPhoneCallStage())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Determine whether this pipeline stage is marked as a Lost stage.
     */
    public function isLostStage(): bool
    {
        $val = $this->properties['lost'] ?? null;

        return $val == 1 || $val === true || $val === 'on';
    }

    /**
     * Resolve the Lost stage for a pipeline: first an explicit properties['lost'] stage,
     * falling back to stages named "Lost" or "Verloren" (case-insensitive).
     */
    public static function resolveLostStageForPipeline(int $pipelineId): ?self
    {
        $stages = self::query()
            ->where('pipeline_id', $pipelineId)
            ->orderBy('id')
            ->get();

        $explicit = $stages->first(fn (self $stage) => $stage->isLostStage());
        if ($explicit) {
            return $explicit;
        }

        return $stages->first(function (self $stage) {
            return in_array(mb_strtolower(trim((string) $stage->name)), ['lost', 'verloren'], true);
        });
    }
}
