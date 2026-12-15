<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Teamtnt\SalesManagement\Models\Campaign;
use Teamtnt\SalesManagement\Models\Contact;
use Teamtnt\SalesManagement\Models\ContactList;
use Teamtnt\SalesManagement\Models\Lead;
use Teamtnt\SalesManagement\Models\LeadActivity;
use Teamtnt\SalesManagement\Models\Pipeline;
use Teamtnt\SalesManagement\Models\PipelineStage;

/*
|--------------------------------------------------------------------------
| Pure Model Unit Tests (no database required)
|--------------------------------------------------------------------------
*/

it('detects phone call stages across truthy and falsy property representations', function () {
    expect((new PipelineStage(['properties' => ['phone_call' => 1]]))->isPhoneCallStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['phone_call' => '1']]))->isPhoneCallStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['phone_call' => true]]))->isPhoneCallStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['phone_call' => 'on']]))->isPhoneCallStage())->toBeTrue();

    expect((new PipelineStage(['properties' => ['phone_call' => 0]]))->isPhoneCallStage())->toBeFalse();
    expect((new PipelineStage(['properties' => ['phone_call' => '0']]))->isPhoneCallStage())->toBeFalse();
    expect((new PipelineStage(['properties' => ['phone_call' => false]]))->isPhoneCallStage())->toBeFalse();
    expect((new PipelineStage(['properties' => []]))->isPhoneCallStage())->toBeFalse();
    expect((new PipelineStage(['properties' => null]))->isPhoneCallStage())->toBeFalse();
});

it('detects lost stages across truthy and falsy property representations', function () {
    expect((new PipelineStage(['properties' => ['lost' => 1]]))->isLostStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['lost' => '1']]))->isLostStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['lost' => true]]))->isLostStage())->toBeTrue();
    expect((new PipelineStage(['properties' => ['lost' => 'on']]))->isLostStage())->toBeTrue();

    expect((new PipelineStage(['properties' => ['lost' => 0]]))->isLostStage())->toBeFalse();
    expect((new PipelineStage(['properties' => ['lost' => false]]))->isLostStage())->toBeFalse();
    expect((new PipelineStage(['properties' => []]))->isLostStage())->toBeFalse();
    expect((new PipelineStage(['properties' => null]))->isLostStage())->toBeFalse();
});

it('classifies call activity outcomes and extracts optional notes', function () {
    $successPlain = new LeadActivity([
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'is_done' => true,
        'description' => LeadActivity::CALL_OUTCOME_SUCCESS,
    ]);
    expect($successPlain->isSuccessfulCall())->toBeTrue();
    expect($successPlain->isFailedCall())->toBeFalse();
    expect($successPlain->callOutcome())->toBe('success');
    expect($successPlain->callNote())->toBeNull();

    $failedWithNote = new LeadActivity([
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'is_done' => true,
        'description' => LeadActivity::CALL_OUTCOME_FAILED.': Mailbox voll',
    ]);
    expect($failedWithNote->isSuccessfulCall())->toBeFalse();
    expect($failedWithNote->isFailedCall())->toBeTrue();
    expect($failedWithNote->callOutcome())->toBe('failed');
    expect($failedWithNote->callNote())->toBe('Mailbox voll');

    $openCallback = new LeadActivity([
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'is_done' => false,
        'description' => 'Wiedervorlage',
    ]);
    expect($openCallback->isCallAttempt())->toBeFalse();
    expect($openCallback->callOutcome())->toBeNull();

    $completedCallback = new LeadActivity([
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'is_done' => true,
        'description' => 'Wiedervorlage',
    ]);
    expect($completedCallback->isCallAttempt())->toBeFalse();
    expect($completedCallback->callOutcome())->toBeNull();
});

it('loads namespaced php translations without leaking vue json keys globally', function () {
    expect(__('sales-management::dashboard.good_day', [], 'de'))->toBe('Guten Tag');
    expect(__('sales-management::dashboard.good_day', [], 'en'))->toBe('Good day');
    expect(__('Open', [], 'de'))->toBe('Open');
});

it('normalizes incoming callback timestamps into the configured app timezone', function () {
    $originalTz = config('app.timezone');

    try {
        config()->set('app.timezone', 'Europe/Berlin');
        $service = new \Teamtnt\SalesManagement\Services\CallDashboardService;

        // Winter CET (+01:00): 08:00Z -> 09:00 Europe/Berlin
        $winter = $service->parseToAppTimezone('2026-12-09T08:00:00.000Z');
        expect($winter->timezoneName)->toBe('Europe/Berlin');
        expect($winter->format('Y-m-d H:i'))->toBe('2026-12-09 09:00');

        // Summer CEST (+02:00): 07:00Z -> 09:00 Europe/Berlin
        $summer = $service->parseToAppTimezone('2026-07-09T07:00:00.000Z');
        expect($summer->timezoneName)->toBe('Europe/Berlin');
        expect($summer->format('Y-m-d H:i'))->toBe('2026-07-09 09:00');

        // Naive datetime string is interpreted in app.timezone without shifting
        $naive = $service->parseToAppTimezone('2026-12-09 09:00:00');
        expect($naive->timezoneName)->toBe('Europe/Berlin');
        expect($naive->format('Y-m-d H:i'))->toBe('2026-12-09 09:00');
    } finally {
        config()->set('app.timezone', $originalTz);
    }
});

it('resolves user initials for assignment avatars', function () {
    $service = new \Teamtnt\SalesManagement\Services\CallDashboardService;

    expect($service->resolveUserInitials('Marko Horvat'))->toBe('MH');
    expect($service->resolveUserInitials('Anna'))->toBe('A');
    expect($service->resolveUserInitials('  Ivan   Kralj  '))->toBe('IK');
    expect($service->resolveUserInitials(null))->toBe('U');
});

/*
|--------------------------------------------------------------------------
| MySQL-backed Feature Tests (mirrors HttpSmokeTest.php setup)
|--------------------------------------------------------------------------
*/

function bootCallDashboardMysqlTest($test): void
{
    if (! env('SM_TEST_DB_DATABASE')) {
        $test->markTestSkipped('Set SM_TEST_DB_DATABASE to a scratch MySQL database to run Call Dashboard feature tests.');
    }

    config()->set('database.connections.sales_management_mysql', [
        'driver' => 'mysql',
        'host' => env('SM_TEST_DB_HOST', '127.0.0.1'),
        'port' => env('SM_TEST_DB_PORT', '3306'),
        'database' => env('SM_TEST_DB_DATABASE'),
        'username' => env('SM_TEST_DB_USERNAME', 'root'),
        'password' => env('SM_TEST_DB_PASSWORD', ''),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ]);
    config()->set('database.default', 'sales_management_mysql');
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('sales-management.userModel', User::class);

    if (! Schema::hasTable('users')) {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    $test->artisan('migrate', ['--force' => true])->assertExitCode(0);

    DB::beginTransaction();

    $test->user = (new User)->forceFill([
        'name' => 'Test Rep',
        'email' => 'rep-'.uniqid().'@example.com',
        'password' => 'not-a-real-hash',
    ]);
    $test->user->save();

    $test->withoutVite();
    $test->actingAs($test->user);

    $test->pipeline = Pipeline::create(['name' => 'Phone Outreach Pipeline']);
    $test->phoneStage = PipelineStage::create([
        'pipeline_id' => $test->pipeline->id,
        'name' => 'Anrufen',
        'color' => '#3F80EA',
        'properties' => ['phone_call' => 1],
    ]);
    $test->otherStage = PipelineStage::create([
        'pipeline_id' => $test->pipeline->id,
        'name' => 'Follow-up',
        'color' => '#4BBF73',
        'properties' => ['phone_call' => 0],
    ]);

    $contactList = ContactList::create(['name' => 'Test Call List']);
    $test->campaign = Campaign::create([
        'name' => 'Q4 Call Campaign',
        'pipeline_id' => $test->pipeline->id,
        'contact_list_id' => $contactList->id,
        'status' => Campaign::CAMPAIGN_STATUS_IN_PROGRESS,
    ]);

    $test->contactOne = Contact::factory()->create([
        'firstname' => 'Anna',
        'lastname' => 'Muster',
        'company_name' => 'Muster GmbH',
        'phone' => '+49 170 1111111',
    ]);
    $test->contactTwo = Contact::factory()->create([
        'firstname' => 'Bernd',
        'lastname' => 'Beispiel',
        'company_name' => 'Beispiel AG',
        'phone' => '+49 170 2222222',
    ]);

    $test->leadOne = Lead::create([
        'campaign_id' => $test->campaign->id,
        'contact_id' => $test->contactOne->id,
        'pipeline_id' => $test->pipeline->id,
        'pipeline_stage_id' => $test->phoneStage->id,
    ]);
    $test->leadTwo = Lead::create([
        'campaign_id' => $test->campaign->id,
        'contact_id' => $test->contactTwo->id,
        'pipeline_id' => $test->pipeline->id,
        'pipeline_stage_id' => $test->phoneStage->id,
    ]);
}

afterEach(function () {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

it('renders the redesigned call dashboard view', function () {
    bootCallDashboardMysqlTest($this);

    $this->get(route('teamtnt.sales-management.dashboard'))
        ->assertOk()
        ->assertSee('<call-dashboard', false)
        ->assertSee('Q4 Call Campaign');
});

it('logs multiple unsuccessful attempts before a successful call without overwriting rows', function () {
    bootCallDashboardMysqlTest($this);

    $url = route('teamtnt.sales-management.dashboard.leads.call', $this->leadOne);

    // Log 3 failed attempts
    $this->postJson($url, ['outcome' => 'failed'])->assertOk()
        ->assertJsonPath('lead.attempts_count', 1)
        ->assertJsonPath('lead.failed_attempts_count', 1)
        ->assertJsonPath('lead.is_reached', false);

    $this->postJson($url, ['outcome' => 'failed', 'note' => 'Besetzt'])->assertOk()
        ->assertJsonPath('lead.attempts_count', 2)
        ->assertJsonPath('lead.failed_attempts_count', 2)
        ->assertJsonPath('lead.last_call.note', 'Besetzt');

    $this->postJson($url, [
        'outcome' => 'failed',
        'callback_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        'callback_note' => 'Morgens probieren',
    ])->assertOk()
        ->assertJsonPath('lead.attempts_count', 3)
        ->assertJsonPath('lead.failed_attempts_count', 3)
        ->assertJsonPath('lead.next_callback.description', 'Morgens probieren');

    // Confirm callback appears in callbacks tab
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'callbacks', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadOne->id);

    // Log 4th attempt as reached
    $this->postJson($url, ['outcome' => 'success', 'note' => 'Termin vereinbart'])
        ->assertOk()
        ->assertJsonPath('lead.attempts_count', 4)
        ->assertJsonPath('lead.failed_attempts_count', 3)
        ->assertJsonPath('lead.successful_attempts_count', 1)
        ->assertJsonPath('lead.is_reached', true);

    // 4 completed call activities + 1 completed callback = 5 rows total, 4 actual call attempts
    expect(LeadActivity::where('lead_id', $this->leadOne->id)->count())->toBe(5);
    expect(LeadActivity::where('lead_id', $this->leadOne->id)->completedCalls()->count())->toBe(4);

    // Check stats reflect 1 open lead (leadTwo) and 1 reached lead (leadOne)
    $this->getJson(route('teamtnt.sales-management.dashboard.stats', ['campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonPath('summary.to_call_total', 1)
        ->assertJsonPath('summary.reached_total', 1)
        ->assertJsonPath('summary.calls_today_total', 4);

    // Check open queue only has leadTwo and reached queue has leadOne
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadTwo->id);

    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'reached', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadOne->id);

    // Check search and recent calls
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'search' => 'Beispiel']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadTwo->id);

    $this->getJson(route('teamtnt.sales-management.dashboard.recent-calls', ['campaign_id' => $this->campaign->id, 'only_mine' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.lead_id', $this->leadOne->id)
        ->assertJsonPath('data.0.calls_count', 4)
        ->assertJsonCount(4, 'data.0.calls')
        ->assertJsonPath('data.0.calls.0.attempt_number', 4)
        ->assertJsonPath('data.0.calls.0.outcome', 'success');
});

it('loads drawer details, stores notes, and prevents cross-lead activity deletion', function () {
    bootCallDashboardMysqlTest($this);

    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadOne), ['outcome' => 'failed'])
        ->assertOk();

    $activity = LeadActivity::where('lead_id', $this->leadOne->id)->firstOrFail();

    $noteId = $this->postJson(route('teamtnt.sales-management.dashboard.leads.notes.store', $this->leadOne), ['note' => 'Wichtige Info'])
        ->assertOk()
        ->assertJsonPath('note.note', 'Wichtige Info')
        ->json('note.id');

    $this->getJson(route('teamtnt.sales-management.dashboard.leads.show', $this->leadOne))
        ->assertOk()
        ->assertJsonCount(1, 'activities')
        ->assertJsonCount(1, 'notes');

    // Cross-lead delete must 404 for both activity and note
    $this->deleteJson(route('teamtnt.sales-management.dashboard.leads.activities.destroy', [$this->leadTwo, $activity]))
        ->assertNotFound();

    $this->deleteJson(route('teamtnt.sales-management.dashboard.leads.notes.destroy', [$this->leadTwo, $noteId]))
        ->assertNotFound();

    // Non-Call activity cannot be deleted via dashboard call activity endpoint
    $meetingActivity = LeadActivity::create([
        'lead_id' => $this->leadOne->id,
        'created_by' => $this->user->id,
        'type' => 'Meeting',
        'description' => 'Termin',
        'start_date' => now(),
        'is_done' => true,
    ]);
    $this->deleteJson(route('teamtnt.sales-management.dashboard.leads.activities.destroy', [$this->leadOne, $meetingActivity]))
        ->assertForbidden();

    // Owner lead delete succeeds for both note and Call activity
    $this->deleteJson(route('teamtnt.sales-management.dashboard.leads.notes.destroy', [$this->leadOne, $noteId]))
        ->assertOk()
        ->assertJsonPath('deleted', true);

    $this->deleteJson(route('teamtnt.sales-management.dashboard.leads.activities.destroy', [$this->leadOne, $activity]))
        ->assertOk()
        ->assertJsonPath('deleted', true)
        ->assertJsonPath('lead.attempts_count', 0);

    // A user with view-dashboard=true and view-activities=false can read dashboard but gets 403 on mutations
    \Illuminate\Support\Facades\Gate::define(config('sales-management.permission_prefix').'.view-activities', fn () => false);

    $this->get(route('teamtnt.sales-management.dashboard'))->assertOk();
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue'))->assertOk();
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadOne), ['outcome' => 'failed'])->assertForbidden();
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.notes.store', $this->leadOne), ['note' => 'Blocked'])->assertForbidden();
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.lost', $this->leadOne), ['reason' => 'Blocked'])->assertForbidden();
});

it('moves a lead to the Lost stage from the drawer without inflating reached stats', function () {
    bootCallDashboardMysqlTest($this);

    $lostStage = PipelineStage::create([
        'pipeline_id' => $this->pipeline->id,
        'name' => 'Lost',
        'color' => '#ff2600',
        'properties' => ['lost' => 1],
    ]);

    // Schedule an open callback on leadOne first
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadOne), [
        'outcome' => 'failed',
        'callback_date' => now()->addDays(2)->toIso8601String(),
    ])->assertOk();

    // Drawer details should advertise the Lost stage
    $this->getJson(route('teamtnt.sales-management.dashboard.leads.show', $this->leadOne))
        ->assertOk()
        ->assertJsonPath('lost_stage.id', $lostStage->id)
        ->assertJsonPath('lost_stage.is_already_lost', false);

    // Mark leadOne as lost
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.lost', $this->leadOne), [
        'reason' => 'Kein Budget',
    ])
        ->assertOk()
        ->assertJsonPath('lost_stage.id', $lostStage->id)
        ->assertJsonPath('activity.description', 'Verloren: Kein Budget');

    expect($this->leadOne->fresh()->pipeline_stage_id)->toBe($lostStage->id);
    expect(LeadActivity::where('lead_id', $this->leadOne->id)->openCallbacks()->count())->toBe(0);

    // LeadOne disappears from open queue and is NOT counted in reached_total
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadTwo->id);

    $this->getJson(route('teamtnt.sales-management.dashboard.stats', ['campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonPath('summary.to_call_total', 1)
        ->assertJsonPath('summary.reached_total', 0);
});

it('handles lead assignment, first-click-wins conflicts, takeover, unassign, and auto-assign on call', function () {
    bootCallDashboardMysqlTest($this);

    $colleague = (new User)->forceFill([
        'name' => 'Colleague Rep',
        'email' => 'colleague-'.uniqid().'@example.com',
        'password' => 'not-a-real-hash',
    ]);
    $colleague->save();

    // 1. Rep 1 assigns leadOne -> assigned
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.assign', $this->leadOne), ['action' => 'assign'])
        ->assertOk()
        ->assertJsonPath('status', 'assigned')
        ->assertJsonPath('lead.assigned_to.id', $this->user->id)
        ->assertJsonPath('lead.assigned_to.is_me', true)
        ->assertJsonPath('lead.assigned_to.initials', 'TR');

    // 2. Colleague tries to assign the already-assigned leadOne -> 409 conflict (first-click-wins)
    $this->actingAs($colleague);
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.assign', $this->leadOne), ['action' => 'assign'])
        ->assertStatus(409)
        ->assertJsonPath('status', 'already_assigned')
        ->assertJsonPath('assigned_to_name', 'Test Rep')
        ->assertJsonPath('lead.assigned_to.id', $this->user->id)
        ->assertJsonPath('lead.assigned_to.is_me', false);

    // 3. Colleague logs a call on leadOne without taking over -> existing owner stays intact
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadOne), ['outcome' => 'failed'])
        ->assertOk()
        ->assertJsonPath('lead.assigned_to.id', $this->user->id);

    // 4. Colleague logs a call on unassigned leadTwo -> auto-assigns to colleague
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadTwo), ['outcome' => 'failed'])
        ->assertOk()
        ->assertJsonPath('lead.assigned_to.id', $colleague->id)
        ->assertJsonPath('lead.assigned_to.is_me', true);

    // 5. Colleague explicitly takes over leadOne -> succeeds
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.assign', $this->leadOne), ['action' => 'takeover'])
        ->assertOk()
        ->assertJsonPath('status', 'assigned')
        ->assertJsonPath('lead.assigned_to.id', $colleague->id)
        ->assertJsonPath('lead.assigned_to.is_me', true);

    // 6. Colleague unassigns leadOne -> unassigned
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.assign', $this->leadOne), ['action' => 'unassign'])
        ->assertOk()
        ->assertJsonPath('status', 'unassigned')
        ->assertJsonPath('lead.assigned_to', null);

    // 7. Permission gate: view-activities=false forbids assign
    \Illuminate\Support\Facades\Gate::define(config('sales-management.permission_prefix').'.view-activities', fn () => false);
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.assign', $this->leadOne), ['action' => 'assign'])
        ->assertForbidden();
});

it('builds the To Do Today personal queue with done-for-today cooldown and assignee filtering in To Call', function () {
    bootCallDashboardMysqlTest($this);

    $colleague = (new User)->forceFill([
        'name' => 'Colleague Rep',
        'email' => 'colleague-'.uniqid().'@example.com',
        'password' => 'not-a-real-hash',
    ]);
    $colleague->save();

    $contactThree = Contact::factory()->create([
        'firstname' => 'Clara',
        'lastname' => 'Call',
        'company_name' => 'Call GmbH',
        'phone' => '+49 170 3333333',
    ]);
    $leadThree = Lead::create([
        'campaign_id' => $this->campaign->id,
        'contact_id' => $contactThree->id,
        'pipeline_id' => $this->pipeline->id,
        'pipeline_stage_id' => $this->phoneStage->id,
    ]);

    // leadOne: assigned to current user (no attempts yet) -> appears in To Do Today
    $this->leadOne->update([
        'assigned_to' => $this->user->id,
        'assigned_at' => now(),
    ]);

    // leadTwo: unassigned, but current user called Not reached yesterday -> appears in To Do Today (legacy follow-up)
    LeadActivity::create([
        'lead_id' => $this->leadTwo->id,
        'created_by' => $this->user->id,
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'start_date' => now()->subDay(),
        'description' => LeadActivity::CALL_OUTCOME_FAILED,
        'is_done' => true,
    ]);

    // leadThree: assigned to colleague -> must NOT appear in personal To Do Today, must appear in all_team=1
    $leadThree->update([
        'assigned_to' => $colleague->id,
        'assigned_at' => now(),
    ]);

    $this->getJson(route('teamtnt.sales-management.dashboard.stats', ['campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonPath('summary.to_do_today_total', 2)
        ->assertJsonPath('summary.to_do_today_called_today', 0)
        ->assertJsonPath('summary.assigned_to_me_total', 1);

    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'today', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'today', 'all_team' => 1, 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(3, 'data');

    // Calling Not reached on leadTwo today hides it from active To Do Today (done for today)
    $this->postJson(route('teamtnt.sales-management.dashboard.leads.call', $this->leadTwo), ['outcome' => 'failed'])
        ->assertOk();

    $this->getJson(route('teamtnt.sales-management.dashboard.stats', ['campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonPath('summary.to_do_today_total', 1)
        ->assertJsonPath('summary.to_do_today_called_today', 1)
        ->assertJsonPath('summary.to_do_today_team_total', 2)
        ->assertJsonPath('summary.to_do_today_team_called_today', 1);

    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'today', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadOne->id);

    // today_status=called_today returns only leads called today (leadTwo at the top)
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'today', 'today_status' => 'called_today', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->leadTwo->id);

    // Backward-compatible include_called_today=1 reveals both leads
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'today', 'include_called_today' => 1, 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Colleague logs a call today on leadThree
    LeadActivity::create([
        'lead_id' => $leadThree->id,
        'created_by' => $colleague->id,
        'type' => LeadActivity::ACTIVITY_TYPE_CALL,
        'start_date' => now(),
        'description' => LeadActivity::CALL_OUTCOME_FAILED,
        'is_done' => true,
    ]);

    // Recently Called with days=1 & only_mine=1 excludes yesterday's call and colleague's call
    $this->getJson(route('teamtnt.sales-management.dashboard.recent-calls', ['campaign_id' => $this->campaign->id, 'days' => 1, 'only_mine' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.lead_id', $this->leadTwo->id)
        ->assertJsonCount(1, 'data.0.calls');

    // Recently Called with days=1 & all users shows both leadTwo and leadThree
    $this->getJson(route('teamtnt.sales-management.dashboard.recent-calls', ['campaign_id' => $this->campaign->id, 'days' => 1, 'only_mine' => 0]))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // In To Call (tab=open), assignee=mine returns leadOne + auto-assigned leadTwo, assignee=unassigned returns 0,
    // and default ordering keeps own/unassigned ahead of colleague's leadThree
    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'assignee' => 'mine', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'assignee' => 'unassigned', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $openIds = $this->getJson(route('teamtnt.sales-management.dashboard.call-queue', ['tab' => 'open', 'campaign_id' => $this->campaign->id]))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->json('data.*.id');

    expect(end($openIds))->toBe($leadThree->id);
});
