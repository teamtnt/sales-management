@extends('sales-management::layouts.app')

@section('title', __('sales-management::dashboard.title'))

@push('styles')
<style>
    .sm-view-switcher {
        display: inline-flex;
        align-items: center;
        background: #e9eef5;
        padding: 3px;
        border-radius: 8px;
        gap: 2px;
    }

    .sm-view-switcher .sm-switcher-btn {
        border: 0;
        border-radius: 6px;
        padding: 0.42rem 0.9rem;
        font-size: 0.825rem;
        font-weight: 500;
        color: #52606d;
        background: transparent;
        line-height: 1.3;
        transition: background-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
        white-space: nowrap;
    }

    .sm-view-switcher .sm-switcher-btn:hover:not(.active) {
        color: #293042;
    }

    .sm-view-switcher .sm-switcher-btn.active {
        background: #ffffff;
        color: #293042;
        font-weight: 600;
        box-shadow: 0 1px 2px rgba(16, 24, 40, 0.08);
    }

    .sm-user-avatar {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        background: rgba(63, 128, 234, 0.14);
        color: #3f80ea;
        font-size: 0.9rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .sm-tour-trigger {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        padding: 0.44rem 0.85rem;
        border-radius: 8px;
        border: 1px solid #dbe3ec;
        background: #ffffff;
        color: #475569;
        font-size: 0.825rem;
        font-weight: 500;
        line-height: 1.3;
        white-space: nowrap;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }

    .sm-tour-trigger:hover {
        background: #f1f5f9;
        border-color: #cbd5e1;
        color: #1e293b;
    }
</style>
@endpush

@section('content')
    <div class="container-fluid p-0">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <div class="d-flex align-items-center gap-3" style="min-width: 0;">
                @if($currentUserName)
                    <div class="sm-user-avatar" aria-hidden="true">{{ $currentUserInitials }}</div>
                @endif
                <div style="min-width: 0;">
                    <h1 class="h3 mb-0 text-truncate">
                        @if($currentUserName)
                            {{ __('sales-management::dashboard.'.$greetingKey) }}, {{ $currentUserName }}
                        @else
                            {{ __('sales-management::dashboard.title') }}
                        @endif
                    </h1>
                    <div class="small text-muted d-flex flex-wrap align-items-center gap-2 mt-1">
                        @if(($callSummary['to_call_total'] ?? 0) > 0)
                            <span>
                                {{ __('sales-management::dashboard.overview_today') }} ·
                                <strong>{{ $callSummary['to_call_total'] }}</strong> {{ __('sales-management::dashboard.open_calls_waiting') }}
                            </span>
                        @else
                            <span>{{ __('sales-management::dashboard.all_open_calls_completed') }}</span>
                        @endif
                        @if($currentUserEmail && $currentUserEmail !== $currentUserName)
                            <span class="badge badge-soft-secondary fw-normal">
                                {{ __('sales-management::dashboard.logged_in_as') }} {{ $currentUserEmail }}
                            </span>
                        @endif
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0">
                <button
                    type="button"
                    class="sm-tour-trigger"
                    onclick="const tabEl = document.getElementById('calls-dashboard-tab'); if (tabEl && window.bootstrap?.Tab) { window.bootstrap.Tab.getOrCreateInstance(tabEl).show(); } window.dispatchEvent(new CustomEvent('sm-start-call-tour'));"
                    title="{{ __('sales-management::dashboard.start_guided_tour') }}"
                >
                    <i class="fas fa-question-circle text-primary"></i>
                    <span>{{ __('sales-management::dashboard.guided_tour') }}</span>
                </button>

                <div class="sm-view-switcher" id="dashboard-view-tabs" role="tablist">
                <button
                    class="sm-switcher-btn active"
                    id="calls-dashboard-tab"
                    data-bs-toggle="tab"
                    data-bs-target="#calls-dashboard-pane"
                    type="button"
                    role="tab"
                    aria-controls="calls-dashboard-pane"
                    aria-selected="true"
                >
                    <i class="fas fa-phone-alt me-1"></i>{{ __('sales-management::dashboard.calls_and_tasks') }}
                </button>
                <button
                    class="sm-switcher-btn"
                    id="email-dashboard-tab"
                    data-bs-toggle="tab"
                    data-bs-target="#email-dashboard-pane"
                    type="button"
                    role="tab"
                    aria-controls="email-dashboard-pane"
                    aria-selected="false"
                >
                    <i class="fas fa-envelope-open-text me-1"></i>{{ __('sales-management::dashboard.email_and_overview') }}
                </button>
                </div>
            </div>
        </div>

        <div class="tab-content" id="dashboard-view-content">
            <div
                class="tab-pane fade show active"
                id="calls-dashboard-pane"
                role="tabpanel"
                aria-labelledby="calls-dashboard-tab"
                tabindex="0"
            >
                <call-dashboard
                    :initial-summary="{{ json_encode($callSummary) }}"
                    :initial-campaigns="{{ json_encode($campaignBreakdown) }}"
                    :initial-chart="{{ json_encode($callChartData) }}"
                    :has-assigned-campaigns="{{ json_encode($hasAssignedCampaigns) }}"
                    :can-manage-activities="{{ json_encode($canManageActivities) }}"
                    :routes="{{ json_encode($dashboardRoutes) }}"
                ></call-dashboard>
            </div>

            <div
                class="tab-pane fade"
                id="email-dashboard-pane"
                role="tabpanel"
                aria-labelledby="email-dashboard-tab"
                tabindex="0"
            >
                <div class="row">
                    <x-sales-management::total-contacts/>
                    <x-sales-management::deliveries/>
                    <x-sales-management::opens/>
                    <x-sales-management::clicks/>
                    <x-sales-management::bounces/>
                    <x-sales-management::spam-complaints/>
                </div>
                <div class="row">
                    <div class="col-12 col-lg-8">
                        <div class="card flex-fill w-100">
                            <div class="card-header">
                                <h5 class="card-title mb-0">{{ __('sales-management::dashboard.open_clicks') }}</h5>
                            </div>
                            <div class="card-body">
                                <div class="chart">
                                    <open-clicks-chart :chart-data='@json($chartData)' chart-type="bar"></open-clicks-chart>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-lg-4 d-flex">
                        <div class="card flex-fill w-100">
                            <div class="card-header">
                                <h5 class="card-title mb-0">{{ __('sales-management::dashboard.feed') }}</h5>
                            </div>
                            <div class="card-body">
                                @foreach($events as $event)
                                    <div class="d-flex align-items-start">
                                        <div class="flex-grow-1">
                                            @if($event->event_type === 'Open')
                                                <strong>Email opened:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'Click')
                                                <strong>{{ __('sales-management::dashboard.email_link_clicked') }}:</strong> <a
                                                    href="{{ $event->getPayload('OriginalLink') }}"
                                                    target="_blank">{{ $event->getPayload('OriginalLink') }}</a>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'SpamComplaint')
                                                <strong>Spam complaint:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'Bounce')
                                                <strong>Email bounced:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'Delivery')
                                                <strong>Email delivered:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'SubscriptionChange')
                                                <strong>Subscription change:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @elseif($event->event_type === 'Sent')
                                                <strong>Message sent:</strong> [{{ $event->message_id }}
                                                ] {{ $event->message?->subject }} <br>
                                                {{ $event->recipient }}
                                            @endif
                                            <br>
                                            <small
                                                class="text-muted">{{ $event->created_at->isToday() ? 'Today ' : $event->created_at->format('d.m.Y') }} {{ $event->created_at->format('g:i A') }}</small><br>

                                        </div>
                                    </div>
                                    <hr>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@stop
