<?php

namespace Teamtnt\SalesManagement\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Teamtnt\SalesManagement\DataTables\LeadActivityDataTable;
use Teamtnt\SalesManagement\Models\LeadActivity;

class LeadActivitiesController extends Controller
{
    public function index(LeadActivityDataTable $dataTable)
    {
        // Get all users who created activities for the filter dropdown
        $users = LeadActivity::select('created_by')
            ->distinct()
            ->with('user')
            ->get()
            ->filter(fn ($leadActivity) => $leadActivity->user)
            ->pluck('user.full_name', 'created_by')
            ->toArray();

        // Check if user can view all activities
        $canViewAllActivities = auth()->user()->can(config('sales-management.permission_prefix').'.view-all-activities');

        return $dataTable->render('sales-management::leadactivity.index', [
            'users' => $users,
            'canViewAllActivities' => $canViewAllActivities,
        ]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $request->validate([
            'description' => 'nullable|string',
            'activity_type' => 'required|string|max:255',
            'activity_start_date' => 'nullable|date',
            'lead_id' => 'required|integer',
        ], [], [
            'description' => 'Beschreibung',
            'activity_type' => 'Activity Type',
            'activity_start_date' => 'Activity Start Date',
            'lead_id' => 'Lead',
        ]);

        $appTz = (string) config('app.timezone');

        $leadActivity = LeadActivity::create([
            'lead_id' => $request->get('lead_id'),
            'created_by' => auth()->id(),
            'description' => $request->get('description'),
            'start_date' => $request->filled('activity_start_date')
                ? Carbon::parse($request->get('activity_start_date'), $appTz)->setTimezone($appTz)
                : Carbon::now($appTz),
            'end_date' => $request->filled('activity_end_date')
                ? Carbon::parse($request->get('activity_end_date'), $appTz)->setTimezone($appTz)
                : null,
            'type' => $request->get('activity_type'),
            'is_done' => $request->get('is_done', 0),
        ]);

        return response()->json(['leadActivity' => $leadActivity->load('user')]);
    }

    public function destroy($lead, $activity)
    {
        $leadActivity = LeadActivity::where('id', $activity)
            ->where('lead_id', $lead)
            ->first();

        $leadActivity->delete();

        return response()->json(200);
    }

    public function update(Request $request, $lead, $activity)
    {
        $leadActivity = LeadActivity::where('id', $activity)
            ->where('lead_id', $lead)
            ->first();

        if (!$leadActivity) {
            return response()->json(404);
        }

        $leadActivity->update([
            'description' => $request->get('description'),
            'is_done' => $request->get('is_done', 1),
            'start_date' => Carbon::now(),
        ]);

        return response()->json(['leadActivity' => $leadActivity->load('user')]);
    }


    public function toggleStatus(LeadActivity $leadActivity)
    {
        $leadActivity->update(['is_done' => ! $leadActivity->is_done]);

        return back();
    }

    /**
     * @return mixed
     * @return \Illuminate\Http\JsonResponse
     */
    public function fetchLeadActivities($lead)
    {
        $leadActivities = LeadActivity::where('lead_id', $lead)
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json(['leadActivities' => $leadActivities->load('user')]);
    }
}
