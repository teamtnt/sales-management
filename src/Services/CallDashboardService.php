<?php

namespace Teamtnt\SalesManagement\Services;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Teamtnt\SalesManagement\Jobs\ApplyTransitionByNameJob;
use Teamtnt\SalesManagement\Models\Campaign;
use Teamtnt\SalesManagement\Models\Lead;
use Teamtnt\SalesManagement\Models\LeadActivity;
use Teamtnt\SalesManagement\Models\LeadNotes;
use Teamtnt\SalesManagement\Models\PipelineStage;

class CallDashboardService
{
    /**
     * @var array<int, int>|null
     */
    protected ?array $cachedPhoneCallStageIds = null;

    protected function prefix(): string
    {
        return (string) config('sales-management.tablePrefix');
    }

    protected function table(string $name): string
    {
        return $this->prefix().$name;
    }

    /**
     * Resolve Phone Call stage IDs once per service instance / request.
     *
     * @return array<int, int>
     */
    protected function phoneCallStageIds(): array
    {
        if ($this->cachedPhoneCallStageIds === null) {
            $this->cachedPhoneCallStageIds = PipelineStage::phoneCallStageIds();
        }

        return $this->cachedPhoneCallStageIds;
    }

    public function resolveUserName($user): ?string
    {
        if (! $user) {
            return null;
        }

        return $user->full_name ?: ($user->name ?: ($user->email ?: null));
    }

    public function resolveUserInitials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($parts)) {
            return 'U';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    /**
     * Check whether the given user is assigned to at least one non-closed campaign
     * that has a Phone Call stage.
     */
    public function userHasAssignedCampaigns(?int $userId): bool
    {
        if (! $userId) {
            return false;
        }

        $phoneCallStageIds = $this->phoneCallStageIds();
        if (empty($phoneCallStageIds)) {
            return false;
        }

        $pipelineIds = PipelineStage::query()
            ->whereIn('id', $phoneCallStageIds)
            ->pluck('pipeline_id')
            ->unique()
            ->values()
            ->all();

        if (empty($pipelineIds)) {
            return false;
        }

        return Campaign::query()
            ->where('status', '!=', Campaign::CAMPAIGN_STATUS_CLOSED)
            ->whereIn('pipeline_id', $pipelineIds)
            ->whereHas('assignees', fn ($q) => $q->where($q->getModel()->getTable().'.id', $userId))
            ->exists();
    }

    /**
     * Return all non-closed campaigns whose pipeline includes at least one Phone Call stage.
     */
    public function getPhoneCallCampaigns(?int $userId = null, bool $onlyMyCampaigns = false): Collection
    {
        $phoneCallStageIds = $this->phoneCallStageIds();
        if (empty($phoneCallStageIds)) {
            return collect();
        }

        $stagesByPipeline = PipelineStage::query()
            ->whereIn('id', $phoneCallStageIds)
            ->get()
            ->groupBy('pipeline_id');

        $pipelineIds = $stagesByPipeline->keys()->all();
        if (empty($pipelineIds)) {
            return collect();
        }

        $query = Campaign::query()
            ->where('status', '!=', Campaign::CAMPAIGN_STATUS_CLOSED)
            ->whereIn('pipeline_id', $pipelineIds)
            ->orderBy('name');

        if ($onlyMyCampaigns && $userId) {
            $query->whereHas('assignees', fn ($q) => $q->where($q->getModel()->getTable().'.id', $userId));
        }

        return $query->get()->map(function (Campaign $campaign) use ($stagesByPipeline) {
            $stages = $stagesByPipeline->get($campaign->pipeline_id, collect());
            $firstStage = $stages->first();

            $campaign->setAttribute('phone_call_stages', $stages->values());
            $campaign->setAttribute('primary_phone_stage', $firstStage);

            return $campaign;
        });
    }

    /**
     * @return array<int, int>
     */
    public function getActivePhoneCallCampaignIds(?int $userId = null, bool $onlyMyCampaigns = false, ?int $campaignId = null): array
    {
        $campaigns = $this->getPhoneCallCampaigns($userId, $onlyMyCampaigns);
        $ids = $campaigns->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        if ($campaignId) {
            return in_array($campaignId, $ids, true) ? [$campaignId] : [];
        }

        return $ids;
    }

    /**
     * Compute top-level KPI summary metrics for the Call Dashboard.
     */
    public function getSummaryStats(?int $userId, int $days = 14, ?int $campaignId = null, bool $onlyMyCampaigns = false): array
    {
        $days = $this->normalizeDays($days);
        $phoneCallStageIds = $this->phoneCallStageIds();
        $campaignIds = $this->getActivePhoneCallCampaignIds($userId, $onlyMyCampaigns, $campaignId);

        if (empty($phoneCallStageIds) || empty($campaignIds)) {
            return $this->emptySummaryStats();
        }

        $leadsTable = $this->table('leads');
        $activitiesTable = $this->table('lead_activities');
        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        // Open callbacks (Wiedervorlagen) scoped strictly to active Phone Call campaigns & stages (distinct leads)
        $callbacksBase = DB::table($activitiesTable)
            ->join($leadsTable, $leadsTable.'.id', '=', $activitiesTable.'.lead_id')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds)
            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
            ->where(function ($q) use ($activitiesTable) {
                $q->where($activitiesTable.'.is_done', 0)
                    ->orWhereNull($activitiesTable.'.is_done');
            })
            ->whereNotNull($activitiesTable.'.start_date');

        $callbacksTotal = (clone $callbacksBase)
            ->distinct($activitiesTable.'.lead_id')
            ->count($activitiesTable.'.lead_id');
        $callbacksDueToday = (clone $callbacksBase)
            ->where($activitiesTable.'.start_date', '<=', $todayEnd)
            ->distinct($activitiesTable.'.lead_id')
            ->count($activitiesTable.'.lead_id');
        $callbacksOverdue = (clone $callbacksBase)
            ->where($activitiesTable.'.start_date', '<', $todayStart)
            ->distinct($activitiesTable.'.lead_id')
            ->count($activitiesTable.'.lead_id');
        $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
        $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';

        $phoneLeadsQuery = DB::table($leadsTable)
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds);

        $totalPhoneLeads = (clone $phoneLeadsQuery)->count();

        $reachedTotal = (clone $phoneLeadsQuery)
            ->whereExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike) {
                $sub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where($activitiesTable.'.is_done', 1)
                    ->where($activitiesTable.'.description', 'like', $successLike);
            })
            ->count();

        $toCallTotal = max(0, $totalPhoneLeads - $reachedTotal);

        $toCallNeverTried = (clone $phoneLeadsQuery)
            ->whereNotExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike, $failedLike) {
                $sub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where($activitiesTable.'.is_done', 1)
                    ->where(function ($q) use ($activitiesTable, $successLike, $failedLike) {
                        $q->where($activitiesTable.'.description', 'like', $successLike)
                            ->orWhere($activitiesTable.'.description', 'like', $failedLike);
                    });
            })
            ->count();

        $toCallRetry = max(0, $toCallTotal - $toCallNeverTried);
        $reachRate = $totalPhoneLeads > 0 ? round(($reachedTotal / $totalPhoneLeads) * 100, 1) : 0.0;

        // Calls today & period (across active scoped campaigns)
        $periodStart = Carbon::today()->subDays($days - 1)->startOfDay();

        $todayCallsBase = DB::table($activitiesTable)
            ->join($leadsTable, $leadsTable.'.id', '=', $activitiesTable.'.lead_id')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
            ->where($activitiesTable.'.is_done', 1)
            ->where(function ($q) use ($activitiesTable, $successLike, $failedLike) {
                $q->where($activitiesTable.'.description', 'like', $successLike)
                    ->orWhere($activitiesTable.'.description', 'like', $failedLike);
            })
            ->whereBetween($activitiesTable.'.start_date', [$todayStart, $todayEnd]);

        $callsTodayTotal = (clone $todayCallsBase)->count();
        $callsTodaySuccessful = (clone $todayCallsBase)
            ->where($activitiesTable.'.description', 'like', $successLike)
            ->count();
        $callsTodayUniqueLeads = (clone $todayCallsBase)
            ->distinct($activitiesTable.'.lead_id')
            ->count($activitiesTable.'.lead_id');
        $callsTodayMine = $userId
            ? (clone $todayCallsBase)->where($activitiesTable.'.created_by', $userId)->count()
            : 0;

        $callsPeriodTotal = DB::table($activitiesTable)
            ->join($leadsTable, $leadsTable.'.id', '=', $activitiesTable.'.lead_id')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
            ->where($activitiesTable.'.is_done', 1)
            ->where(function ($q) use ($activitiesTable, $successLike, $failedLike) {
                $q->where($activitiesTable.'.description', 'like', $successLike)
                    ->orWhere($activitiesTable.'.description', 'like', $failedLike);
            })
            ->where($activitiesTable.'.start_date', '>=', $periodStart)
            ->count();

        $toDoTodayTotal = $this->applyTodayTodoScope(clone $phoneLeadsQuery, $userId, false, 'pending')->count();
        $toDoTodayCalledToday = $this->applyTodayTodoScope(clone $phoneLeadsQuery, $userId, false, 'called_today')->count();
        $toDoTodayTeamTotal = $this->applyTodayTodoScope(clone $phoneLeadsQuery, $userId, true, 'pending')->count();
        $toDoTodayTeamCalledToday = $this->applyTodayTodoScope(clone $phoneLeadsQuery, $userId, true, 'called_today')->count();

        $assignedToMeTotal = $userId
            ? (clone $phoneLeadsQuery)
                ->where($leadsTable.'.assigned_to', $userId)
                ->whereNotExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike) {
                    $sub->selectRaw('1')
                        ->from($activitiesTable)
                        ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                        ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                        ->where($activitiesTable.'.is_done', 1)
                        ->where($activitiesTable.'.description', 'like', $successLike);
                })
                ->count()
            : 0;

        return [
            'to_call_total' => $toCallTotal,
            'to_call_never_tried' => $toCallNeverTried,
            'to_call_retry' => $toCallRetry,
            'reached_total' => $reachedTotal,
            'total_phone_leads' => $totalPhoneLeads,
            'reach_rate' => $reachRate,
            'calls_today_total' => $callsTodayTotal,
            'calls_today_mine' => $callsTodayMine,
            'calls_today_successful' => $callsTodaySuccessful,
            'calls_today_unique_leads' => $callsTodayUniqueLeads,
            'calls_period_total' => $callsPeriodTotal,
            'callbacks_total' => $callbacksTotal,
            'callbacks_due_today' => $callbacksDueToday,
            'callbacks_overdue' => $callbacksOverdue,
            'to_do_today_total' => $toDoTodayTotal,
            'to_do_today_called_today' => $toDoTodayCalledToday,
            'to_do_today_team_total' => $toDoTodayTeamTotal,
            'to_do_today_team_called_today' => $toDoTodayTeamCalledToday,
            'assigned_to_me_total' => $assignedToMeTotal,
        ];
    }

    /**
     * Per-campaign progress & call statistics for campaigns with a Phone Call stage.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCampaignBreakdown(?int $userId = null, bool $onlyMyCampaigns = false): array
    {
        $campaigns = $this->getPhoneCallCampaigns($userId, $onlyMyCampaigns);
        if ($campaigns->isEmpty()) {
            return [];
        }

        $phoneCallStageIds = $this->phoneCallStageIds();
        $campaignIds = $campaigns->pluck('id')->map(fn ($id) => (int) $id)->all();

        $leadsTable = $this->table('leads');
        $activitiesTable = $this->table('lead_activities');
        $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
        $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';

        // Total phone-stage leads per campaign
        $totalsByCampaign = DB::table($leadsTable)
            ->selectRaw($leadsTable.'.campaign_id, COUNT(*) as total_leads')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds)
            ->groupBy($leadsTable.'.campaign_id')
            ->pluck('total_leads', 'campaign_id');

        // Reached leads per campaign
        $reachedByCampaign = DB::table($leadsTable)
            ->selectRaw($leadsTable.'.campaign_id, COUNT(*) as reached_leads')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds)
            ->whereExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike) {
                $sub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where($activitiesTable.'.is_done', 1)
                    ->where($activitiesTable.'.description', 'like', $successLike);
            })
            ->groupBy($leadsTable.'.campaign_id')
            ->pluck('reached_leads', 'campaign_id');

        // Leads with >= 1 completed attempt (to compute retry vs never tried)
        $triedByCampaign = DB::table($leadsTable)
            ->selectRaw($leadsTable.'.campaign_id, COUNT(*) as tried_leads')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds)
            ->whereExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike, $failedLike) {
                $sub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where($activitiesTable.'.is_done', 1)
                    ->where(function ($q) use ($activitiesTable, $successLike, $failedLike) {
                        $q->where($activitiesTable.'.description', 'like', $successLike)
                            ->orWhere($activitiesTable.'.description', 'like', $failedLike);
                    });
            })
            ->groupBy($leadsTable.'.campaign_id')
            ->pluck('tried_leads', 'campaign_id');

        // Total completed call attempts on phone-stage leads per campaign
        $attemptsByCampaign = DB::table($activitiesTable)
            ->join($leadsTable, $leadsTable.'.id', '=', $activitiesTable.'.lead_id')
            ->selectRaw($leadsTable.'.campaign_id, COUNT(*) as total_attempts')
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds)
            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
            ->where($activitiesTable.'.is_done', 1)
            ->where(function ($q) use ($activitiesTable, $successLike, $failedLike) {
                $q->where($activitiesTable.'.description', 'like', $successLike)
                    ->orWhere($activitiesTable.'.description', 'like', $failedLike);
            })
            ->groupBy($leadsTable.'.campaign_id')
            ->pluck('total_attempts', 'campaign_id');

        return $campaigns->map(function (Campaign $campaign) use (
            $totalsByCampaign,
            $reachedByCampaign,
            $triedByCampaign,
            $attemptsByCampaign
        ) {
            $totalLeads = (int) ($totalsByCampaign[$campaign->id] ?? 0);
            $reachedLeads = (int) ($reachedByCampaign[$campaign->id] ?? 0);
            $triedLeads = (int) ($triedByCampaign[$campaign->id] ?? 0);
            $openLeads = max(0, $totalLeads - $reachedLeads);
            $retryLeads = max(0, $triedLeads - $reachedLeads);
            $totalAttempts = (int) ($attemptsByCampaign[$campaign->id] ?? 0);
            $progressPercent = $totalLeads > 0 ? (int) round(($reachedLeads / $totalLeads) * 100) : 0;

            $stage = $campaign->getAttribute('primary_phone_stage');

            return [
                'id' => (int) $campaign->id,
                'name' => $campaign->name,
                'stage_name' => $stage?->name,
                'stage_color' => $stage?->color ?: '#3F80EA',
                'total_leads' => $totalLeads,
                'open_leads' => $openLeads,
                'retry_leads' => $retryLeads,
                'reached_leads' => $reachedLeads,
                'total_attempts' => $totalAttempts,
                'progress_percent' => $progressPercent,
            ];
        })->values()->all();
    }

    /**
     * Daily call activity counts (successful vs failed) for Chart.js.
     */
    public function getDailyCallChart(
        int $days = 14,
        ?int $userId = null,
        bool $onlyMine = false,
        ?int $campaignId = null,
        bool $onlyMyCampaigns = false
    ): array {
        $days = $this->normalizeDays($days);
        $startDate = Carbon::today()->subDays($days - 1)->startOfDay();
        $endDate = Carbon::today()->endOfDay();

        $campaignIds = $this->getActivePhoneCallCampaignIds($userId, $onlyMyCampaigns, $campaignId);

        $grouped = collect();
        if (! empty($campaignIds)) {
            $leadsTable = $this->table('leads');
            $activitiesTable = $this->table('lead_activities');
            $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
            $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';

            $rows = DB::table($activitiesTable)
                ->join($leadsTable, $leadsTable.'.id', '=', $activitiesTable.'.lead_id')
                ->selectRaw(
                    'DATE('.$activitiesTable.'.start_date) as call_date, '
                    .'SUM(CASE WHEN '.$activitiesTable.'.description LIKE ? THEN 1 ELSE 0 END) as successful_count, '
                    .'SUM(CASE WHEN '.$activitiesTable.'.description LIKE ? THEN 1 ELSE 0 END) as failed_count',
                    [$successLike, $failedLike]
                )
                ->whereIn($leadsTable.'.campaign_id', $campaignIds)
                ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                ->where($activitiesTable.'.is_done', 1)
                ->whereBetween($activitiesTable.'.start_date', [$startDate, $endDate])
                ->when($onlyMine && $userId, fn ($q) => $q->where($activitiesTable.'.created_by', $userId))
                ->groupBy(DB::raw('DATE('.$activitiesTable.'.start_date)'))
                ->get()
                ->keyBy('call_date');

            $grouped = $rows;
        }

        $labels = [];
        $dates = [];
        $successful = [];
        $failed = [];

        foreach (CarbonPeriod::create($startDate, '1 day', $endDate) as $day) {
            $key = $day->format('Y-m-d');
            $row = $grouped->get($key);

            $dates[] = $key;
            $labels[] = $day->format('d.m.');
            $successful[] = (int) ($row->successful_count ?? 0);
            $failed[] = (int) ($row->failed_count ?? 0);
        }

        return [
            'labels' => $labels,
            'dates' => $dates,
            'successful' => $successful,
            'failed' => $failed,
        ];
    }

    /**
     * Scope a leads query (DB Builder or Eloquent) to the "To Do Today" worklist.
     *
     * @param  string  $todayStatus  'pending' | 'called_today' | 'all'
     */
    protected function applyTodayTodoScope($query, ?int $userId, bool $allTeam = false, string $todayStatus = 'pending')
    {
        $leadsTable = $this->table('leads');
        $activitiesTable = $this->table('lead_activities');
        $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
        $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';
        $todayStart = Carbon::today()->startOfDay()->toDateTimeString();
        $todayEnd = Carbon::today()->endOfDay()->toDateTimeString();

        // Only open (unreached) leads
        $query->whereNotExists(function ($sub) use ($activitiesTable, $leadsTable, $successLike) {
            $sub->selectRaw('1')
                ->from($activitiesTable)
                ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                ->where($activitiesTable.'.is_done', 1)
                ->where($activitiesTable.'.description', 'like', $successLike);
        });

        // Ownership / relevance filter
        if (! $allTeam) {
            if (! $userId) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($ownerQ) use ($leadsTable, $activitiesTable, $userId, $successLike, $failedLike, $todayEnd) {
                    $ownerQ->where($leadsTable.'.assigned_to', $userId)
                        ->orWhereExists(function ($cbSub) use ($activitiesTable, $leadsTable, $userId, $todayEnd) {
                            $cbSub->selectRaw('1')
                                ->from($activitiesTable)
                                ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                                ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                                ->where(function ($doneQ) use ($activitiesTable) {
                                    $doneQ->where($activitiesTable.'.is_done', 0)
                                        ->orWhereNull($activitiesTable.'.is_done');
                                })
                                ->whereNotNull($activitiesTable.'.start_date')
                                ->where($activitiesTable.'.start_date', '<=', $todayEnd)
                                ->where($activitiesTable.'.created_by', $userId);
                        })
                        ->orWhere(function ($legacyQ) use ($leadsTable, $activitiesTable, $userId, $successLike, $failedLike) {
                            $legacyQ->whereNull($leadsTable.'.assigned_to')
                                ->whereExists(function ($callSub) use ($activitiesTable, $leadsTable, $userId, $successLike, $failedLike) {
                                    $callSub->selectRaw('1')
                                        ->from($activitiesTable.' as la')
                                        ->whereColumn('la.lead_id', $leadsTable.'.id')
                                        ->where('la.type', LeadActivity::ACTIVITY_TYPE_CALL)
                                        ->where('la.is_done', 1)
                                        ->where('la.description', 'like', $failedLike)
                                        ->where('la.created_by', $userId)
                                        ->whereNotExists(function ($newerSub) use ($activitiesTable, $successLike, $failedLike) {
                                            $newerSub->selectRaw('1')
                                                ->from($activitiesTable.' as la2')
                                                ->whereColumn('la2.lead_id', 'la.lead_id')
                                                ->where('la2.type', LeadActivity::ACTIVITY_TYPE_CALL)
                                                ->where('la2.is_done', 1)
                                                ->where(function ($typeQ) use ($successLike, $failedLike) {
                                                    $typeQ->where('la2.description', 'like', $successLike)
                                                        ->orWhere('la2.description', 'like', $failedLike);
                                                })
                                                ->where(function ($cmpQ) {
                                                    $cmpQ->whereColumn('la2.start_date', '>', 'la.start_date')
                                                        ->orWhere(function ($tieQ) {
                                                            $tieQ->whereColumn('la2.start_date', 'la.start_date')
                                                                ->whereColumn('la2.id', '>', 'la.id');
                                                        });
                                                });
                                        });
                                });
                        });
                });
            }
        } else {
            $query->where(function ($teamQ) use ($leadsTable, $activitiesTable, $failedLike, $todayEnd) {
                $teamQ->whereNotNull($leadsTable.'.assigned_to')
                    ->orWhereExists(function ($cbSub) use ($activitiesTable, $leadsTable, $todayEnd) {
                        $cbSub->selectRaw('1')
                            ->from($activitiesTable)
                            ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                            ->where(function ($doneQ) use ($activitiesTable) {
                                $doneQ->where($activitiesTable.'.is_done', 0)
                                    ->orWhereNull($activitiesTable.'.is_done');
                            })
                            ->whereNotNull($activitiesTable.'.start_date')
                            ->where($activitiesTable.'.start_date', '<=', $todayEnd);
                    })
                    ->orWhereExists(function ($failedSub) use ($activitiesTable, $leadsTable, $failedLike) {
                        $failedSub->selectRaw('1')
                            ->from($activitiesTable)
                            ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                            ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                            ->where($activitiesTable.'.is_done', 1)
                            ->where($activitiesTable.'.description', 'like', $failedLike);
                    });
            });
        }

        // Done-for-today cooldown filter
        if ($todayStatus === 'pending') {
            $query->where(function ($pendingQ) use ($activitiesTable, $leadsTable, $successLike, $failedLike, $todayStart, $todayEnd) {
                $pendingQ->whereNotExists(function ($calledTodaySub) use ($activitiesTable, $leadsTable, $successLike, $failedLike, $todayStart, $todayEnd) {
                    $calledTodaySub->selectRaw('1')
                        ->from($activitiesTable)
                        ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                        ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                        ->where($activitiesTable.'.is_done', 1)
                        ->where(function ($descQ) use ($activitiesTable, $successLike, $failedLike) {
                            $descQ->where($activitiesTable.'.description', 'like', $successLike)
                                ->orWhere($activitiesTable.'.description', 'like', $failedLike);
                        })
                        ->whereBetween($activitiesTable.'.start_date', [$todayStart, $todayEnd]);
                })->orWhereExists(function ($dueCbSub) use ($activitiesTable, $leadsTable, $todayEnd) {
                    $dueCbSub->selectRaw('1')
                        ->from($activitiesTable)
                        ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                        ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                        ->where(function ($doneQ) use ($activitiesTable) {
                            $doneQ->where($activitiesTable.'.is_done', 0)
                                ->orWhereNull($activitiesTable.'.is_done');
                        })
                        ->whereNotNull($activitiesTable.'.start_date')
                        ->where($activitiesTable.'.start_date', '<=', $todayEnd);
                });
            });
        } elseif ($todayStatus === 'called_today') {
            $query->whereExists(function ($calledTodaySub) use ($activitiesTable, $leadsTable, $successLike, $failedLike, $todayStart, $todayEnd) {
                $calledTodaySub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where($activitiesTable.'.is_done', 1)
                    ->where(function ($descQ) use ($activitiesTable, $successLike, $failedLike) {
                        $descQ->where($activitiesTable.'.description', 'like', $successLike)
                            ->orWhere($activitiesTable.'.description', 'like', $failedLike);
                    })
                    ->whereBetween($activitiesTable.'.start_date', [$todayStart, $todayEnd]);
            })->whereNotExists(function ($dueCbSub) use ($activitiesTable, $leadsTable, $todayEnd) {
                $dueCbSub->selectRaw('1')
                    ->from($activitiesTable)
                    ->whereColumn($activitiesTable.'.lead_id', $leadsTable.'.id')
                    ->where($activitiesTable.'.type', LeadActivity::ACTIVITY_TYPE_CALL)
                    ->where(function ($doneQ) use ($activitiesTable) {
                        $doneQ->where($activitiesTable.'.is_done', 0)
                            ->orWhereNull($activitiesTable.'.is_done');
                    })
                    ->whereNotNull($activitiesTable.'.start_date')
                    ->where($activitiesTable.'.start_date', '<=', $todayEnd);
            });
        }

        return $query;
    }

    /**
     * Return paginated leads for the Call Queue ('today' | 'open' | 'callbacks' | 'reached').
     */
    public function getCallQueue(array $filters): array
    {
        $tab = in_array($filters['tab'] ?? 'open', ['today', 'open', 'callbacks', 'reached'], true)
            ? $filters['tab']
            : 'open';
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        $onlyMyCampaigns = (bool) ($filters['only_my_campaigns'] ?? false);
        $campaignId = ! empty($filters['campaign_id']) ? (int) $filters['campaign_id'] : null;
        $attempts = (string) ($filters['attempts'] ?? 'all');
        $assignee = (string) ($filters['assignee'] ?? 'all');
        $requestedTodayStatus = $filters['today_status'] ?? null;
        $todayStatus = in_array($requestedTodayStatus, ['pending', 'called_today', 'all'], true)
            ? $requestedTodayStatus
            : (((bool) ($filters['include_called_today'] ?? false)) ? 'all' : 'pending');
        $allTeam = (bool) ($filters['all_team'] ?? false);
        $search = trim((string) ($filters['search'] ?? ''));
        $perPage = max(10, min(50, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $phoneCallStageIds = $this->phoneCallStageIds();
        $campaignIds = $this->getActivePhoneCallCampaignIds($userId, $onlyMyCampaigns, $campaignId);

        if (empty($campaignIds) || empty($phoneCallStageIds)) {
            return $this->emptyPaginatedResponse($perPage);
        }

        $leadsTable = $this->table('leads');
        $activitiesTable = $this->table('lead_activities');
        $contactsTable = $this->table('contacts');
        $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
        $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';

        $query = Lead::query()
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereIn($leadsTable.'.pipeline_stage_id', $phoneCallStageIds);

        if ($tab === 'today') {
            $this->applyTodayTodoScope($query, $userId, $allTeam, $todayStatus);
        } elseif ($tab === 'callbacks') {
            $query->whereHas('activities', fn ($q) => $q->openCallbacks());
        } elseif ($tab === 'open') {
            $query->whereDoesntHave('activities', function ($q) use ($successLike) {
                $q->completedCalls()->where('description', 'like', $successLike);
            });
        } else {
            $query->whereHas('activities', function ($q) use ($successLike) {
                $q->completedCalls()->where('description', 'like', $successLike);
            });
        }

        if ($tab !== 'today') {
            if ($assignee === 'unassigned') {
                $query->whereNull($leadsTable.'.assigned_to');
            } elseif ($assignee === 'mine') {
                if ($userId) {
                    $query->where($leadsTable.'.assigned_to', $userId);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
        }

        // Attempts filter using subquery count of completed calls
        $attemptsSubquery = "(SELECT COUNT(*) FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND {$activitiesTable}.is_done = 1 AND ({$activitiesTable}.description LIKE ? OR {$activitiesTable}.description LIKE ?))";
        if ($attempts === 'none') {
            $query->whereRaw("{$attemptsSubquery} = 0", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike]);
        } elseif ($attempts === '1_2') {
            $query->whereRaw("{$attemptsSubquery} BETWEEN 1 AND 2", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike]);
        } elseif ($attempts === '3_plus') {
            $query->whereRaw("{$attemptsSubquery} >= 3", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike]);
        }

        // Search filter across contact fields
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->whereHas('contact', function ($q) use ($like, $contactsTable) {
                $q->where(function ($inner) use ($like, $contactsTable) {
                    $inner->where($contactsTable.'.firstname', 'like', $like)
                        ->orWhere($contactsTable.'.lastname', 'like', $like)
                        ->orWhere($contactsTable.'.company_name', 'like', $like)
                        ->orWhere($contactsTable.'.phone', 'like', $like)
                        ->orWhere($contactsTable.'.email', 'like', $like)
                        ->orWhereRaw("CONCAT(COALESCE({$contactsTable}.firstname, ''), ' ', COALESCE({$contactsTable}.lastname, '')) LIKE ?", [$like]);
                });
            });
        }

        // Ordering
        if ($tab === 'today') {
            $todayStart = Carbon::today()->startOfDay()->toDateTimeString();
            $todayEnd = Carbon::today()->endOfDay()->toDateTimeString();
            $openCbMinSql = "(SELECT MIN({$activitiesTable}.start_date) FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND ({$activitiesTable}.is_done = 0 OR {$activitiesTable}.is_done IS NULL) AND {$activitiesTable}.start_date IS NOT NULL AND {$activitiesTable}.start_date <= ?)";
            $calledTodayExistsSql = "EXISTS (SELECT 1 FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND {$activitiesTable}.is_done = 1 AND ({$activitiesTable}.description LIKE ? OR {$activitiesTable}.description LIKE ?) AND {$activitiesTable}.start_date BETWEEN ? AND ?)";
            $dueCbExistsSql = "EXISTS (SELECT 1 FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND ({$activitiesTable}.is_done = 0 OR {$activitiesTable}.is_done IS NULL) AND {$activitiesTable}.start_date IS NOT NULL AND {$activitiesTable}.start_date <= ?)";
            $overdueCbExistsSql = "EXISTS (SELECT 1 FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND ({$activitiesTable}.is_done = 0 OR {$activitiesTable}.is_done IS NULL) AND {$activitiesTable}.start_date IS NOT NULL AND {$activitiesTable}.start_date < ?)";
            $lastCallSql = "(SELECT MAX({$activitiesTable}.start_date) FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND {$activitiesTable}.is_done = 1 AND ({$activitiesTable}.description LIKE ? OR {$activitiesTable}.description LIKE ?))";

            if ($todayStatus === 'called_today') {
                // Most recently called today first so just-logged items appear right at the top
                $query->orderByRaw("COALESCE({$lastCallSql}, '1970-01-01 00:00:00') DESC", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike])
                    ->orderByDesc($leadsTable.'.id');
            } else {
                // 1) Actionable items before already-called-today items
                $query->orderByRaw(
                    "(CASE WHEN (NOT {$calledTodayExistsSql}) OR {$dueCbExistsSql} THEN 0 ELSE 1 END) ASC",
                    [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike, $todayStart, $todayEnd, LeadActivity::ACTIVITY_TYPE_CALL, $todayEnd]
                );

                // 2) Overdue callbacks -> due-today callbacks -> retry leads -> assigned new leads
                $query->orderByRaw(
                    "(CASE WHEN {$overdueCbExistsSql} THEN 0 WHEN {$dueCbExistsSql} THEN 1 WHEN {$attemptsSubquery} > 0 THEN 2 ELSE 3 END) ASC",
                    [LeadActivity::ACTIVITY_TYPE_CALL, $todayStart, LeadActivity::ACTIVITY_TYPE_CALL, $todayEnd, LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike]
                );

                // 3) Earliest callback first, then oldest last call first, then assigned_at / id
                $query->orderByRaw("COALESCE({$openCbMinSql}, '9999-12-31 23:59:59') ASC", [LeadActivity::ACTIVITY_TYPE_CALL, $todayEnd])
                    ->orderByRaw("COALESCE({$lastCallSql}, '9999-12-31 23:59:59') ASC", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike])
                    ->orderByRaw("COALESCE({$leadsTable}.assigned_at, '9999-12-31 23:59:59') ASC")
                    ->orderByDesc($leadsTable.'.id');
            }
        } elseif ($tab === 'callbacks') {
            $nextCbSql = "(SELECT MIN({$activitiesTable}.start_date) FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND ({$activitiesTable}.is_done = 0 OR {$activitiesTable}.is_done IS NULL) AND {$activitiesTable}.start_date IS NOT NULL)";
            $query->orderByRaw("{$nextCbSql} ASC", [LeadActivity::ACTIVITY_TYPE_CALL]);
        } elseif ($tab === 'reached') {
            $lastCallSql = "(SELECT MAX({$activitiesTable}.start_date) FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND {$activitiesTable}.is_done = 1 AND ({$activitiesTable}.description LIKE ? OR {$activitiesTable}.description LIKE ?))";
            $query->orderByRaw("{$lastCallSql} DESC", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike]);
        } else {
            // Due/overdue callbacks first, then unassigned & my leads ahead of colleagues' leads, then fewest attempts first, then newest leads
            $hasDueCallbackSql = "(CASE WHEN EXISTS (SELECT 1 FROM {$activitiesTable} WHERE {$activitiesTable}.lead_id = {$leadsTable}.id AND {$activitiesTable}.type = ? AND ({$activitiesTable}.is_done = 0 OR {$activitiesTable}.is_done IS NULL) AND {$activitiesTable}.start_date <= ?) THEN 0 ELSE 1 END)";
            $query->orderByRaw($hasDueCallbackSql.' ASC', [LeadActivity::ACTIVITY_TYPE_CALL, Carbon::today()->endOfDay()->toDateTimeString()]);

            if ($userId) {
                $query->orderByRaw("(CASE WHEN {$leadsTable}.assigned_to IS NULL OR {$leadsTable}.assigned_to = ? THEN 0 ELSE 1 END) ASC", [$userId]);
            } else {
                $query->orderByRaw("(CASE WHEN {$leadsTable}.assigned_to IS NULL THEN 0 ELSE 1 END) ASC");
            }

            $query->orderByRaw("{$attemptsSubquery} ASC", [LeadActivity::ACTIVITY_TYPE_CALL, $successLike, $failedLike])
                ->orderByDesc($leadsTable.'.id');
        }

        $paginator = $query
            ->with(['contact', 'contact.tags', 'tags', 'campaign', 'stage', 'assignee', 'activities.user'])
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => $paginator->getCollection()->map(fn (Lead $lead) => $this->formatLeadForQueue($lead, $userId))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    /**
     * Return paginated chronological log of completed phone call activities ("Kürzlich angerufen").
     */
    public function getRecentCalls(array $filters): array
    {
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        $onlyMine = (bool) ($filters['only_mine'] ?? false);
        $onlyMyCampaigns = (bool) ($filters['only_my_campaigns'] ?? false);
        $campaignId = ! empty($filters['campaign_id']) ? (int) $filters['campaign_id'] : null;
        $outcome = (string) ($filters['outcome'] ?? 'all');
        $days = isset($filters['days']) && $filters['days'] !== '' ? (int) $filters['days'] : null;
        $search = trim((string) ($filters['search'] ?? ''));
        $perPage = max(10, min(50, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $campaignIds = $this->getActivePhoneCallCampaignIds($userId, $onlyMyCampaigns, $campaignId);
        if (empty($campaignIds) || ($onlyMine && ! $userId)) {
            return $this->emptyPaginatedResponse($perPage);
        }

        $leadsTable = $this->table('leads');
        $activitiesTable = $this->table('lead_activities');
        $contactsTable = $this->table('contacts');
        $successLike = LeadActivity::CALL_OUTCOME_SUCCESS.'%';
        $failedLike = LeadActivity::CALL_OUTCOME_FAILED.'%';
        $daysCutoff = $days ? Carbon::today()->subDays(max(1, $days) - 1)->startOfDay() : null;

        $applyCallFilters = function ($aq) use ($activitiesTable, $onlyMine, $userId, $outcome, $successLike, $failedLike, $daysCutoff) {
            $aq->completedCalls();

            if ($onlyMine && $userId) {
                $aq->where($activitiesTable.'.created_by', $userId);
            }

            if ($outcome === 'success') {
                $aq->where($activitiesTable.'.description', 'like', $successLike);
            } elseif ($outcome === 'failed') {
                $aq->where($activitiesTable.'.description', 'like', $failedLike);
            }

            if ($daysCutoff) {
                $aq->where($activitiesTable.'.start_date', '>=', $daysCutoff);
            }

            return $aq;
        };

        $query = Lead::query()
            ->whereIn($leadsTable.'.campaign_id', $campaignIds)
            ->whereHas('activities', fn ($aq) => $applyCallFilters($aq));

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like, $contactsTable, $activitiesTable, $applyCallFilters) {
                $q->whereHas('contact', function ($cq) use ($like, $contactsTable) {
                    $cq->where($contactsTable.'.firstname', 'like', $like)
                        ->orWhere($contactsTable.'.lastname', 'like', $like)
                        ->orWhere($contactsTable.'.company_name', 'like', $like)
                        ->orWhere($contactsTable.'.phone', 'like', $like)
                        ->orWhere($contactsTable.'.email', 'like', $like);
                })->orWhereHas('activities', function ($aq) use ($like, $activitiesTable, $applyCallFilters) {
                    $applyCallFilters($aq)->where($activitiesTable.'.description', 'like', $like);
                });
            });
        }

        $latestCallAtSubquery = $applyCallFilters(
            LeadActivity::query()
                ->selectRaw("MAX({$activitiesTable}.start_date)")
                ->whereColumn("{$activitiesTable}.lead_id", "{$leadsTable}.id")
        );

        $latestCallIdSubquery = $applyCallFilters(
            LeadActivity::query()
                ->selectRaw("MAX({$activitiesTable}.id)")
                ->whereColumn("{$activitiesTable}.lead_id", "{$leadsTable}.id")
        );

        $paginator = $query
            ->orderByDesc($latestCallAtSubquery)
            ->orderByDesc($latestCallIdSubquery)
            ->with(['contact', 'campaign', 'stage', 'activities.user'])
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => $paginator->getCollection()->map(function (Lead $lead) use ($onlyMine, $userId, $outcome, $daysCutoff) {
                $contact = $lead->contact;

                $allCompletedCalls = $lead->activities
                    ->filter(fn (LeadActivity $a) => $a->isCallAttempt())
                    ->sortBy(fn (LeadActivity $a) => [$a->start_date?->getTimestamp() ?? 0, (int) $a->id])
                    ->values();

                $attemptNumberById = [];
                foreach ($allCompletedCalls as $index => $attempt) {
                    $attemptNumberById[(int) $attempt->id] = $index + 1;
                }

                $matchingCalls = $allCompletedCalls->filter(function (LeadActivity $a) use ($onlyMine, $userId, $outcome, $daysCutoff) {
                    if ($onlyMine && $userId && (int) $a->created_by !== $userId) {
                        return false;
                    }

                    if ($outcome === 'success' && ! $a->isSuccessfulCall()) {
                        return false;
                    }

                    if ($outcome === 'failed' && ! $a->isFailedCall()) {
                        return false;
                    }

                    if ($daysCutoff && (! $a->start_date || $a->start_date->lt($daysCutoff))) {
                        return false;
                    }

                    return true;
                })->sortByDesc(fn (LeadActivity $a) => [$a->start_date?->getTimestamp() ?? 0, (int) $a->id])->values();

                if ($matchingCalls->isEmpty()) {
                    return null;
                }

                /** @var LeadActivity $latestCall */
                $latestCall = $matchingCalls->first();

                $serializedCalls = $matchingCalls->map(fn (LeadActivity $a) => [
                    'id' => (int) $a->id,
                    'attempt_number' => $attemptNumberById[(int) $a->id] ?? 1,
                    'outcome' => $a->callOutcome(),
                    'description' => $a->description,
                    'note' => $a->callNote(),
                    'start_date' => $a->start_date?->toIso8601String(),
                    'user_name' => $this->resolveUserName($a->user),
                ])->values()->all();

                return [
                    'id' => (int) $latestCall->id,
                    'lead_id' => (int) $lead->id,
                    'outcome' => $latestCall->callOutcome(),
                    'description' => $latestCall->description,
                    'note' => $latestCall->callNote(),
                    'start_date' => $latestCall->start_date?->toIso8601String(),
                    'user_name' => $this->resolveUserName($latestCall->user),
                    'contact' => $contact ? [
                        'id' => (int) $contact->id,
                        'fullname' => trim(($contact->firstname ?? '').' '.($contact->lastname ?? '')),
                        'company_name' => $contact->company_name,
                        'phone' => $contact->phone,
                        'email' => $contact->email,
                        'edit_url' => route('teamtnt.sales-management.contacts.edit', $contact->id),
                    ] : null,
                    'campaign' => $lead->campaign ? [
                        'id' => (int) $lead->campaign->id,
                        'name' => $lead->campaign->name,
                    ] : null,
                    'lead_attempts_count' => $allCompletedCalls->count(),
                    'lead_is_reached' => $allCompletedCalls->contains(fn (LeadActivity $a) => $a->isSuccessfulCall()),
                    'calls_count' => count($serializedCalls),
                    'calls' => $serializedCalls,
                ];
            })->filter()->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    public function parseToAppTimezone(string $value): Carbon
    {
        $appTz = (string) config('app.timezone');

        return Carbon::parse($value, $appTz)->setTimezone($appTz);
    }

    /**
     * Assign, unassign, or take over a lead for a sales rep (first-click-wins on 'assign').
     */
    public function assignLead(Lead $lead, int $userId, string $action = 'assign'): array
    {
        $relations = ['contact', 'contact.tags', 'tags', 'campaign', 'stage', 'assignee', 'activities.user'];

        if ($action === 'takeover') {
            $lead->assigned_to = $userId;
            $lead->assigned_at = Carbon::now();
            $lead->save();
            $lead->load($relations);

            return [
                'status' => 'assigned',
                'lead' => $this->formatLeadForQueue($lead, $userId),
            ];
        }

        if ($action === 'unassign') {
            if ($lead->assigned_to !== null && (int) $lead->assigned_to !== $userId) {
                $lead->load($relations);

                return [
                    'status' => 'already_assigned',
                    'assigned_to_name' => $this->resolveUserName($lead->assignee),
                    'lead' => $this->formatLeadForQueue($lead, $userId),
                ];
            }

            if ($lead->assigned_to !== null) {
                $lead->assigned_to = null;
                $lead->assigned_at = null;
                $lead->save();
            }

            $lead->load($relations);

            return [
                'status' => 'unassigned',
                'lead' => $this->formatLeadForQueue($lead, $userId),
            ];
        }

        // Default 'assign': atomic first-click-wins
        if ((int) $lead->assigned_to === $userId) {
            $lead->load($relations);

            return [
                'status' => 'assigned',
                'lead' => $this->formatLeadForQueue($lead, $userId),
            ];
        }

        $updated = Lead::query()
            ->whereKey($lead->id)
            ->whereNull('assigned_to')
            ->update([
                'assigned_to' => $userId,
                'assigned_at' => Carbon::now(),
            ]);

        $lead->refresh();
        $lead->load($relations);

        if ($updated === 0 && (int) $lead->assigned_to !== $userId) {
            return [
                'status' => 'already_assigned',
                'assigned_to_name' => $this->resolveUserName($lead->assignee),
                'lead' => $this->formatLeadForQueue($lead, $userId),
            ];
        }

        return [
            'status' => 'assigned',
            'lead' => $this->formatLeadForQueue($lead, $userId),
        ];
    }

    /**
     * Log a new call attempt for a lead (always creates a new LeadActivity row) and optionally schedule a callback.
     */
    public function logCall(
        Lead $lead,
        int $userId,
        string $outcome,
        ?string $note = null,
        ?string $callbackDate = null,
        ?string $callbackNote = null,
        bool $completeOpenCallbacks = false
    ): array {
        $prefix = $outcome === 'success'
            ? LeadActivity::CALL_OUTCOME_SUCCESS
            : LeadActivity::CALL_OUTCOME_FAILED;

        $trimmedNote = trim((string) $note);
        $description = $trimmedNote !== '' ? "{$prefix}: {$trimmedNote}" : $prefix;

        $activity = LeadActivity::create([
            'lead_id' => $lead->id,
            'created_by' => $userId,
            'type' => LeadActivity::ACTIVITY_TYPE_CALL,
            'start_date' => Carbon::now(),
            'description' => $description,
            'is_done' => true,
        ]);

        // Auto-assign unassigned lead to the rep who logged the call
        if ($lead->assigned_to === null) {
            Lead::query()
                ->whereKey($lead->id)
                ->whereNull('assigned_to')
                ->update([
                    'assigned_to' => $userId,
                    'assigned_at' => Carbon::now(),
                ]);
            $lead->refresh();
        }

        // Complete open callbacks if explicitly requested or when customer was successfully reached
        if ($completeOpenCallbacks || $outcome === 'success') {
            LeadActivity::query()
                ->where('lead_id', $lead->id)
                ->openCallbacks()
                ->update(['is_done' => true]);
        }

        $callback = null;
        if ($callbackDate !== null && trim($callbackDate) !== '') {
            $callback = LeadActivity::create([
                'lead_id' => $lead->id,
                'created_by' => $userId,
                'type' => LeadActivity::ACTIVITY_TYPE_CALL,
                'start_date' => $this->parseToAppTimezone($callbackDate),
                'description' => trim((string) $callbackNote) ?: 'Wiedervorlage',
                'is_done' => false,
            ]);
        }

        $lead->load(['contact', 'contact.tags', 'tags', 'campaign', 'stage', 'assignee', 'activities.user']);

        return [
            'activity' => $this->formatActivity($activity->load('user')),
            'callback' => $callback ? $this->formatActivity($callback->load('user')) : null,
            'lead' => $this->formatLeadForQueue($lead, $userId),
        ];
    }

    /**
     * Return full details for the LeadCallDrawer slide-over.
     */
    public function getLeadDrawerDetails(Lead $lead, ?int $currentUserId = null): array
    {
        $lead->load([
            'contact',
            'contact.tags',
            'tags',
            'campaign',
            'stage',
            'assignee',
            'activities.user',
            'notes.user',
        ]);

        $summary = $this->formatLeadForQueue($lead, $currentUserId);

        $allActivities = $lead->activities
            ->sortByDesc(fn (LeadActivity $a) => ($a->start_date?->getTimestamp() ?? $a->created_at?->getTimestamp() ?? 0).'-'.str_pad((string) $a->id, 10, '0', STR_PAD_LEFT))
            ->values();

        // Assign sequential attempt numbers (#1, #2, ...) to completed calls chronologically
        $chronologicalCalls = $lead->activities
            ->filter(fn (LeadActivity $a) => $a->isCallAttempt())
            ->sortBy(fn (LeadActivity $a) => ($a->start_date?->getTimestamp() ?? 0).'-'.str_pad((string) $a->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $attemptNumberMap = [];
        foreach ($chronologicalCalls as $idx => $call) {
            $attemptNumberMap[$call->id] = $idx + 1;
        }

        $activities = $allActivities->map(function (LeadActivity $activity) use ($attemptNumberMap) {
            $formatted = $this->formatActivity($activity);
            $formatted['attempt_number'] = $attemptNumberMap[$activity->id] ?? null;

            return $formatted;
        })->values()->all();

        $notes = $lead->notes->map(fn (LeadNotes $note) => $this->formatNote($note))->values()->all();
        $lostStage = PipelineStage::resolveLostStageForPipeline((int) $lead->pipeline_id);

        return [
            'lead' => $summary,
            'lost_stage' => $lostStage ? [
                'id' => (int) $lostStage->id,
                'name' => $lostStage->name,
                'is_already_lost' => (int) $lead->pipeline_stage_id === (int) $lostStage->id,
            ] : null,
            'contact_details' => $lead->contact ? [
                'job_title' => $lead->contact->job_title,
                'address' => $lead->contact->address,
                'postal' => $lead->contact->postal,
                'city' => $lead->contact->city,
                'country' => $lead->contact->country,
                'url' => $lead->contact->url,
                'external_profile_url' => $lead->contact->external_profile_url,
            ] : null,
            'activities' => $activities,
            'notes' => $notes,
        ];
    }

    /**
     * Move a lead to its pipeline's Lost stage, close open callbacks, and record a Call audit entry.
     */
    public function markLeadAsLost(Lead $lead, int $userId, ?string $reason = null): array
    {
        $lostStage = PipelineStage::resolveLostStageForPipeline((int) $lead->pipeline_id);
        if (! $lostStage) {
            abort(422, 'No Lost stage configured for this pipeline.');
        }

        $lead->pipeline_stage_id = $lostStage->id;
        $lead->save();

        LeadActivity::query()
            ->where('lead_id', $lead->id)
            ->openCallbacks()
            ->update(['is_done' => true]);

        $trimmedReason = trim((string) $reason);
        $description = $trimmedReason !== '' ? "Verloren: {$trimmedReason}" : 'Verloren';

        $activity = LeadActivity::create([
            'lead_id' => $lead->id,
            'created_by' => $userId,
            'type' => LeadActivity::ACTIVITY_TYPE_CALL,
            'start_date' => Carbon::now((string) config('app.timezone')),
            'description' => $description,
            'is_done' => true,
        ]);

        if ($lead->campaign) {
            $transitionName = 'transition.stage.changed.'.$lead->pipeline_stage_id;
            foreach ($lead->campaign->publishedWorkflows() as $workflow) {
                ApplyTransitionByNameJob::dispatch($lead->id, $workflow->id, $transitionName);
            }
        }

        return [
            'lead_id' => (int) $lead->id,
            'lost_stage' => [
                'id' => (int) $lostStage->id,
                'name' => $lostStage->name,
            ],
            'activity' => $this->formatActivity($activity->load('user')),
        ];
    }

    public function formatNote(LeadNotes $note): array
    {
        $appTz = (string) config('app.timezone');
        $rawCreated = $note->created_at;
        $createdIso = null;
        if ($rawCreated instanceof Carbon) {
            $createdIso = $rawCreated->copy()->setTimezone($appTz)->toIso8601String();
        } elseif (is_numeric($rawCreated)) {
            $createdIso = Carbon::createFromTimestamp((int) $rawCreated, $appTz)->toIso8601String();
        } elseif (is_string($rawCreated) && $rawCreated !== '') {
            $createdIso = $this->parseToAppTimezone($rawCreated)->toIso8601String();
        }

        return [
            'id' => (int) $note->id,
            'note' => $note->note,
            'type' => $note->type,
            'created_at' => $createdIso,
            'user_name' => $this->resolveUserName($note->user),
        ];
    }

    public function formatActivity(LeadActivity $activity): array
    {
        return [
            'id' => (int) $activity->id,
            'lead_id' => (int) $activity->lead_id,
            'type' => $activity->type,
            'description' => $activity->description,
            'note' => $activity->callNote(),
            'outcome' => $activity->callOutcome(),
            'is_done' => (bool) $activity->is_done,
            'start_date' => $activity->start_date?->toIso8601String(),
            'created_at' => $activity->created_at?->toIso8601String(),
            'user_name' => $this->resolveUserName($activity->user),
        ];
    }

    public function formatLeadForQueue(Lead $lead, ?int $currentUserId = null): array
    {
        $contact = $lead->contact;
        $activities = $lead->activities ?? collect();

        $completedCalls = $activities
            ->filter(fn (LeadActivity $a) => $a->isCallAttempt())
            ->sortByDesc(fn (LeadActivity $a) => ($a->start_date?->getTimestamp() ?? 0).'-'.str_pad((string) $a->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $failedCount = $completedCalls->filter(fn (LeadActivity $a) => $a->isFailedCall())->count();
        $successCount = $completedCalls->filter(fn (LeadActivity $a) => $a->isSuccessfulCall())->count();
        $lastCall = $completedCalls->first();

        $openCallbacks = $activities
            ->filter(fn (LeadActivity $a) => $a->type === LeadActivity::ACTIVITY_TYPE_CALL && ! $a->is_done && $a->start_date !== null)
            ->sortBy(fn (LeadActivity $a) => $a->start_date->getTimestamp())
            ->values();

        $nextCallback = $openCallbacks->first();

        $contactTags = $contact?->tags ?? collect();
        $leadTags = $lead->tags ?? collect();
        $mergedTags = $contactTags->concat($leadTags)
            ->unique('name')
            ->map(fn ($tag) => [
                'id' => (int) $tag->id,
                'name' => $tag->name,
                'is_unsubscribed' => strtolower((string) $tag->name) === 'unsubscribed',
            ])
            ->values()
            ->all();

        $isUnsubscribed = collect($mergedTags)->contains('is_unsubscribed', true);

        $offerBaseUrl = config('sales-management.offer_url') ?: config('services.primeros.OFFER_URL');
        $offerUrl = null;
        if ($offerBaseUrl && $contact) {
            $query = http_build_query([
                'company_id' => $contact->uuid ?? '',
                'bsha_lead_id' => $lead->id,
                'bsha_campaign_id' => $lead->campaign_id,
            ]);
            $offerUrl = $offerBaseUrl.'?'.$query;
        }

        $assigneeName = $lead->assigned_to ? $this->resolveUserName($lead->assignee) : null;

        return [
            'id' => (int) $lead->id,
            'campaign' => $lead->campaign ? [
                'id' => (int) $lead->campaign->id,
                'name' => $lead->campaign->name,
            ] : null,
            'stage' => $lead->stage ? [
                'id' => (int) $lead->stage->id,
                'name' => $lead->stage->name,
                'color' => $lead->stage->color ?: '#3F80EA',
            ] : null,
            'preferred_contact_method' => $lead->preferred_contact_method,
            'preferred_contact_time' => $lead->preferred_contact_time,
            'created_at' => $lead->created_at?->toIso8601String(),
            'assigned_to' => $lead->assigned_to ? [
                'id' => (int) $lead->assigned_to,
                'name' => $assigneeName ?: 'User #'.$lead->assigned_to,
                'initials' => $this->resolveUserInitials($assigneeName),
                'is_me' => $currentUserId !== null && (int) $lead->assigned_to === (int) $currentUserId,
                'assigned_at' => $lead->assigned_at?->toIso8601String(),
            ] : null,
            'called_today' => $lastCall && $lastCall->start_date ? $lastCall->start_date->isToday() : false,
            'contact' => $contact ? [
                'id' => (int) $contact->id,
                'firstname' => $contact->firstname,
                'lastname' => $contact->lastname,
                'fullname' => trim(($contact->firstname ?? '').' '.($contact->lastname ?? '')),
                'company_name' => $contact->company_name,
                'phone' => $contact->phone,
                'email' => $contact->email,
                'external_profile_url' => $contact->external_profile_url,
                'edit_url' => route('teamtnt.sales-management.contacts.edit', $contact->id),
                'offer_url' => $offerUrl,
            ] : null,
            'tags' => $mergedTags,
            'is_unsubscribed' => $isUnsubscribed,
            'attempts_count' => $completedCalls->count(),
            'failed_attempts_count' => $failedCount,
            'successful_attempts_count' => $successCount,
            'is_reached' => $successCount > 0,
            'last_call' => $lastCall ? [
                'id' => (int) $lastCall->id,
                'date' => $lastCall->start_date?->toIso8601String(),
                'outcome' => $lastCall->callOutcome(),
                'description' => $lastCall->description,
                'note' => $lastCall->callNote(),
                'user_name' => $this->resolveUserName($lastCall->user),
            ] : null,
            'next_callback' => $nextCallback ? [
                'id' => (int) $nextCallback->id,
                'date' => $nextCallback->start_date?->toIso8601String(),
                'description' => $nextCallback->description,
                'is_overdue' => $nextCallback->start_date->lt(Carbon::today()->startOfDay()),
                'is_today' => $nextCallback->start_date->isToday(),
            ] : null,
        ];
    }

    protected function normalizeDays(int $days): int
    {
        return in_array($days, [7, 14, 30], true) ? $days : 14;
    }

    protected function emptySummaryStats(): array
    {
        return [
            'to_call_total' => 0,
            'to_call_never_tried' => 0,
            'to_call_retry' => 0,
            'reached_total' => 0,
            'total_phone_leads' => 0,
            'reach_rate' => 0.0,
            'calls_today_total' => 0,
            'calls_today_mine' => 0,
            'calls_today_successful' => 0,
            'calls_today_unique_leads' => 0,
            'calls_period_total' => 0,
            'callbacks_total' => 0,
            'callbacks_due_today' => 0,
            'callbacks_overdue' => 0,
            'to_do_today_total' => 0,
            'to_do_today_called_today' => 0,
            'to_do_today_team_total' => 0,
            'to_do_today_team_called_today' => 0,
            'assigned_to_me_total' => 0,
        ];
    }

    protected function emptyPaginatedResponse(int $perPage): array
    {
        return [
            'data' => [],
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'from' => null,
                'to' => null,
            ],
        ];
    }
}
