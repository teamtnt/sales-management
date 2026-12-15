<?php

namespace Teamtnt\SalesManagement\Http\Controllers;

use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Teamtnt\SalesManagement\Models\Lead;
use Teamtnt\SalesManagement\Models\LeadActivity;
use Teamtnt\SalesManagement\Models\LeadNotes;
use Teamtnt\SalesManagement\Models\PostmarkEvent;
use Teamtnt\SalesManagement\Services\CallDashboardService;

class DashboardController extends Controller
{
    public function __construct(protected CallDashboardService $callDashboardService)
    {
    }

    public function index()
    {
        $user = auth()->user();
        $userId = $user?->id;

        $currentUserName = $this->callDashboardService->resolveUserName($user);
        $currentUserEmail = $user?->email;
        $currentUserInitials = $this->resolveInitials($currentUserName);
        $greetingKey = $this->resolveGreetingKey();

        $events = PostmarkEvent::with('message')
            ->orderBy('created_at', 'DESC')
            ->paginate(50);

        $chartData = $this->getChartData();

        $callSummary = $this->callDashboardService->getSummaryStats($userId);
        $campaignBreakdown = $this->callDashboardService->getCampaignBreakdown($userId);
        $callChartData = $this->callDashboardService->getDailyCallChart(14, $userId);
        $hasAssignedCampaigns = $this->callDashboardService->userHasAssignedCampaigns($userId);
        $canManageActivities = (bool) ($user?->can(config('sales-management.permission_prefix').'.view-activities') ?? false);

        $dashboardRoutes = [
            'stats' => route('teamtnt.sales-management.dashboard.stats'),
            'callQueue' => route('teamtnt.sales-management.dashboard.call-queue'),
            'recentCalls' => route('teamtnt.sales-management.dashboard.recent-calls'),
            'logCall' => route('teamtnt.sales-management.dashboard.leads.call', ':leadId'),
            'assignLead' => route('teamtnt.sales-management.dashboard.leads.assign', ':leadId'),
            'markLost' => route('teamtnt.sales-management.dashboard.leads.lost', ':leadId'),
            'leadDetails' => route('teamtnt.sales-management.dashboard.leads.show', ':leadId'),
            'storeNote' => route('teamtnt.sales-management.dashboard.leads.notes.store', ':leadId'),
            'destroyNote' => route('teamtnt.sales-management.dashboard.leads.notes.destroy', [':leadId', ':noteId']),
            'destroyActivity' => route('teamtnt.sales-management.dashboard.leads.activities.destroy', [':leadId', ':activityId']),
        ];

        return view('sales-management::dashboard.index', compact(
            'events',
            'chartData',
            'callSummary',
            'campaignBreakdown',
            'callChartData',
            'hasAssignedCampaigns',
            'canManageActivities',
            'dashboardRoutes',
            'currentUserName',
            'currentUserEmail',
            'currentUserInitials',
            'greetingKey'
        ));
    }

    protected function resolveInitials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($parts)) {
            return 'U';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    protected function resolveGreetingKey(): string
    {
        $hour = now()->hour;

        if ($hour < 12) {
            return 'good_morning';
        }

        if ($hour < 18) {
            return 'good_day';
        }

        return 'good_evening';
    }

    public function stats(Request $request): JsonResponse
    {
        $userId = auth()->id();
        $days = $request->integer('days', 14);
        $campaignId = $request->filled('campaign_id') ? $request->integer('campaign_id') : null;
        $onlyMyCampaigns = $request->boolean('only_my_campaigns');
        $onlyMineChart = $request->boolean('only_mine_chart');

        return response()->json([
            'summary' => $this->callDashboardService->getSummaryStats($userId, $days, $campaignId, $onlyMyCampaigns),
            'campaigns' => $this->callDashboardService->getCampaignBreakdown($userId, $onlyMyCampaigns),
            'chart' => $this->callDashboardService->getDailyCallChart($days, $userId, $onlyMineChart, $campaignId, $onlyMyCampaigns),
        ]);
    }

    public function callQueue(Request $request): JsonResponse
    {
        $result = $this->callDashboardService->getCallQueue([
            'user_id' => auth()->id(),
            'tab' => $request->get('tab', 'open'),
            'campaign_id' => $request->get('campaign_id'),
            'attempts' => $request->get('attempts', 'all'),
            'assignee' => $request->get('assignee', 'all'),
            'today_status' => $request->get('today_status'),
            'include_called_today' => $request->boolean('include_called_today'),
            'all_team' => $request->boolean('all_team'),
            'search' => $request->get('search', ''),
            'only_my_campaigns' => $request->boolean('only_my_campaigns'),
            'page' => $request->integer('page', 1),
            'per_page' => $request->integer('per_page', 20),
        ]);

        return response()->json($result);
    }

    public function recentCalls(Request $request): JsonResponse
    {
        $result = $this->callDashboardService->getRecentCalls([
            'user_id' => auth()->id(),
            'only_mine' => $request->boolean('only_mine'),
            'only_my_campaigns' => $request->boolean('only_my_campaigns'),
            'campaign_id' => $request->get('campaign_id'),
            'outcome' => $request->get('outcome', 'all'),
            'days' => $request->get('days'),
            'search' => $request->get('search', ''),
            'page' => $request->integer('page', 1),
            'per_page' => $request->integer('per_page', 20),
        ]);

        return response()->json($result);
    }

    public function logCall(Request $request, Lead $lead): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => 'required|in:success,failed',
            'note' => 'nullable|string|max:2000',
            'callback_date' => 'nullable|date',
            'callback_note' => 'nullable|string|max:500',
            'complete_open_callbacks' => 'nullable|boolean',
        ]);

        $result = $this->callDashboardService->logCall(
            lead: $lead,
            userId: (int) auth()->id(),
            outcome: $validated['outcome'],
            note: $validated['note'] ?? null,
            callbackDate: $validated['callback_date'] ?? null,
            callbackNote: $validated['callback_note'] ?? null,
            completeOpenCallbacks: (bool) ($validated['complete_open_callbacks'] ?? false),
        );

        return response()->json($result);
    }

    public function assignLead(Request $request, Lead $lead): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'nullable|in:assign,unassign,takeover',
        ]);

        $result = $this->callDashboardService->assignLead(
            lead: $lead,
            userId: (int) auth()->id(),
            action: $validated['action'] ?? 'assign',
        );

        $statusCode = ($result['status'] ?? null) === 'already_assigned' ? 409 : 200;

        return response()->json($result, $statusCode);
    }

    public function markLeadLost(Request $request, Lead $lead): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        $result = $this->callDashboardService->markLeadAsLost(
            lead: $lead,
            userId: (int) auth()->id(),
            reason: $validated['reason'] ?? null,
        );

        return response()->json($result);
    }

    public function leadDetails(Lead $lead): JsonResponse
    {
        return response()->json(
            $this->callDashboardService->getLeadDrawerDetails($lead, auth()->id())
        );
    }

    public function storeLeadNote(Request $request, Lead $lead): JsonResponse
    {
        $validated = $request->validate([
            'note' => 'required|string|max:5000',
        ]);

        $note = new LeadNotes();
        $note->lead_id = $lead->id;
        $note->created_by = auth()->id();
        $note->note = $validated['note'];
        $note->type = LeadActivity::ACTIVITY_TYPE_CALL;
        $note->save();

        return response()->json([
            'note' => $this->callDashboardService->formatNote($note->load('user')),
        ]);
    }

    public function destroyLeadNote(Lead $lead, LeadNotes $note): JsonResponse
    {
        if ((int) $note->lead_id !== (int) $lead->id) {
            abort(404);
        }

        $note->delete();

        return response()->json([
            'deleted' => true,
        ]);
    }

    public function destroyLeadActivity(Lead $lead, LeadActivity $activity): JsonResponse
    {
        if ((int) $activity->lead_id !== (int) $lead->id) {
            abort(404);
        }

        if ($activity->type !== LeadActivity::ACTIVITY_TYPE_CALL) {
            abort(403, 'Only call activities can be deleted from the call dashboard.');
        }

        $activity->delete();

        $lead->load(['contact', 'contact.tags', 'tags', 'campaign', 'stage', 'assignee', 'activities.user']);

        return response()->json([
            'deleted' => true,
            'lead' => $this->callDashboardService->formatLeadForQueue($lead, auth()->id()),
        ]);
    }

    public function getChartData()
    {
        $startDate = now()->subDays(30)->startOfDay();
        $endDate = now()->endOfDay();

        $eventsTable = config('sales-management.tablePrefix').'postmark_events';

        $grouped = DB::table($eventsTable)
            ->selectRaw(
                'DATE(created_at) as event_date, '
                ."SUM(CASE WHEN event_type = 'Open' THEN 1 ELSE 0 END) as opens_count, "
                ."SUM(CASE WHEN event_type = 'Click' THEN 1 ELSE 0 END) as clicks_count"
            )
            ->whereIn('event_type', ['Open', 'Click'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get()
            ->keyBy('event_date');

        $opensData = [];
        $clicksData = [];
        $labels = [];

        foreach (CarbonPeriod::create($startDate, '1 day', $endDate) as $date) {
            $key = $date->format('Y-m-d');
            $row = $grouped->get($key);

            $opensData[] = (int) ($row->opens_count ?? 0);
            $clicksData[] = (int) ($row->clicks_count ?? 0);
            $labels[] = $key;
        }

        return [
            'labels' => $labels,
            'opens' => $opensData,
            'clicks' => $clicksData,
        ];
    }
}
