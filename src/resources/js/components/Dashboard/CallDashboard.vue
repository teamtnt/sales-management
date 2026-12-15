<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';
import CallActivityChart from './CallActivityChart.vue';
import LeadCallDrawer from './LeadCallDrawer.vue';
import CallDashboardTour from './CallDashboardTour.vue';
import { getCampaignColor, getCampaignPillStyle, getCampaignChipStyle } from './campaignColors';

const { t, locale } = useI18n();

const props = defineProps({
    initialSummary: {
        type: Object,
        required: true,
    },
    initialCampaigns: {
        type: Array,
        required: true,
    },
    initialChart: {
        type: Object,
        required: true,
    },
    hasAssignedCampaigns: {
        type: Boolean,
        default: false,
    },
    canManageActivities: {
        type: Boolean,
        default: true,
    },
    routes: {
        type: Object,
        required: true,
    },
});

const summary = ref({ ...props.initialSummary });
const campaigns = ref([...props.initialCampaigns]);
const chartData = ref({ ...props.initialChart });

const campaignColorIds = computed(() => {
    const ids = new Set();
    for (const c of props.initialCampaigns || []) {
        if (c?.id != null) ids.add(Number(c.id));
    }
    for (const c of campaigns.value || []) {
        if (c?.id != null) ids.add(Number(c.id));
    }
    return Array.from(ids).sort((a, b) => a - b);
});

const campaignPillStyle = (campaignId) => getCampaignPillStyle(campaignId, campaignColorIds.value);
const campaignDotColor = (campaignId) => getCampaignColor(campaignId, campaignColorIds.value).dot;
const campaignChipStyle = (campaignId) => getCampaignChipStyle(campaignId, campaignColorIds.value);

const chartDays = ref(14);
const onlyMineChart = ref(false);

const activeTab = ref((props.initialSummary?.to_do_today_total ?? 0) > 0 ? 'today' : 'open'); // 'today' | 'open' | 'callbacks' | 'reached' | 'recent'
const selectedCampaignId = ref('');
const attemptsFilter = ref('all');
const assigneeFilter = ref('all');
const todayStatus = ref('pending'); // 'pending' | 'called_today'
const allTeamToday = ref(false);
const recentOutcomeFilter = ref('all');
const recentDays = ref((props.initialSummary?.calls_today_total ?? 0) > 0 ? '1' : ''); // '1' | '7' | '30' | ''
const onlyMineRecent = ref(false);
const onlyMyCampaigns = ref(false);
const searchQuery = ref('');

const queueRows = ref([]);
const queueMeta = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0, from: null, to: null });
const recentRows = ref([]);
const recentMeta = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0, from: null, to: null });
const expandedRecentLeadIds = ref({});
const loadingList = ref(false);
const loadingStats = ref(false);
const busyLeadIds = ref({});
const busyAssignLeadIds = ref({});
const confirmTakeoverLeadId = ref(null);

const drawerOpen = ref(false);
const drawerLeadId = ref(null);

const TOUR_STORAGE_KEY = 'sm_call_dashboard_tour_seen_v1';
const tourOpen = ref(false);
const showWelcomeBanner = ref(false);

const readTourSeen = () => {
    try {
        return window.localStorage.getItem(TOUR_STORAGE_KEY) === '1';
    } catch {
        return true;
    }
};

const markTourSeen = () => {
    showWelcomeBanner.value = false;
    try {
        window.localStorage.setItem(TOUR_STORAGE_KEY, '1');
    } catch {
        // Ignore storage errors in private mode
    }
};

const tourSteps = computed(() => [
    {
        target: '[data-tour="kpi-cards"]',
        title: t('tour.kpi.title'),
        description: t('tour.kpi.desc'),
        bullets: [
            t('tour.kpi.b1'),
            t('tour.kpi.b2'),
            t('tour.kpi.b3'),
            t('tour.kpi.b4'),
        ],
    },
    {
        target: '[data-tour="campaign-overview"]',
        title: t('tour.campaigns.title'),
        description: t('tour.campaigns.desc'),
    },
    {
        target: '[data-tour="call-stats"]',
        title: t('tour.stats.title'),
        description: t('tour.stats.desc'),
    },
    {
        target: '[data-tour="call-tabs"]',
        title: t('tour.tabs.title'),
        description: t('tour.tabs.desc'),
        bullets: [
            t('tour.tabs.b0'),
            t('tour.tabs.b1'),
            t('tour.tabs.b2'),
            t('tour.tabs.b3'),
            t('tour.tabs.b4'),
        ],
    },
    {
        target: '[data-tour="call-toolbar"]',
        title: t('tour.filters.title'),
        description: t('tour.filters.desc'),
    },
    {
        target: '[data-tour="call-actions"]',
        fallbackTarget: '[data-tour="call-table"]',
        title: t('tour.actions.title'),
        description: t('tour.actions.desc'),
        bullets: [
            t('tour.actions.b1'),
            t('tour.actions.b2'),
            t('tour.actions.b3'),
        ],
    },
    {
        target: '[data-tour="call-details-btn"]',
        fallbackTarget: '[data-tour="call-table"]',
        title: t('tour.details.title'),
        description: t('tour.details.desc'),
    },
]);

const startTour = async () => {
    if (!['today', 'open'].includes(activeTab.value) || (activeTab.value === 'today' && !queueRows.value.length)) {
        activeTab.value = 'open';
        await fetchQueue(1);
    }
    showWelcomeBanner.value = false;
    tourOpen.value = true;
};

const onExternalStartTour = () => {
    startTour();
};

let searchTimeout = null;
let listRequestSeq = 0;
let statsRequestSeq = 0;

const isQueueTab = computed(() => ['today', 'open', 'callbacks', 'reached'].includes(activeTab.value));
const currentMeta = computed(() => (isQueueTab.value ? queueMeta.value : recentMeta.value));
const todayPendingCount = computed(() =>
    allTeamToday.value ? (summary.value.to_do_today_team_total ?? 0) : (summary.value.to_do_today_total ?? 0)
);
const todayCalledCount = computed(() =>
    allTeamToday.value ? (summary.value.to_do_today_team_called_today ?? 0) : (summary.value.to_do_today_called_today ?? 0)
);

const selectedCampaignName = computed(() => {
    if (!selectedCampaignId.value) return null;
    const found = campaigns.value.find((c) => String(c.id) === String(selectedCampaignId.value));
    return found ? found.name : null;
});

const chartPeriodTotal = computed(() => {
    const successful = (chartData.value?.successful || []).reduce((sum, n) => sum + Number(n || 0), 0);
    const failed = (chartData.value?.failed || []).reduce((sum, n) => sum + Number(n || 0), 0);
    return successful + failed;
});

const dateLocale = computed(() => (locale.value === 'de' ? 'de-DE' : 'en-GB'));

const formatDateTime = (val) => {
    if (!val) return '';
    const date = new Date(val);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(dateLocale.value, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
};

const formatShortDateTime = (val) => {
    if (!val) return '';
    const date = new Date(val);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(dateLocale.value, {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
};

const attemptBadgeClass = (lead) => {
    if (lead.is_reached) return 'badge-soft-success';
    if (lead.attempts_count === 0) return 'badge-soft-secondary';
    if (lead.attempts_count >= 3) return 'badge-soft-danger';
    return 'badge-soft-warning';
};

const preferredLabel = (method) => {
    return {
        email: t('Email'),
        phone: t('Phone'),
        email_and_phone: t('Email / Phone'),
    }[method] || null;
};

const fetchStats = async () => {
    const reqId = ++statsRequestSeq;
    loadingStats.value = true;
    try {
        const { data } = await axios.get(props.routes.stats, {
            params: {
                days: chartDays.value,
                campaign_id: selectedCampaignId.value || undefined,
                only_my_campaigns: onlyMyCampaigns.value ? 1 : 0,
                only_mine_chart: onlyMineChart.value ? 1 : 0,
            },
        });
        if (reqId !== statsRequestSeq) return;
        summary.value = data.summary;
        campaigns.value = data.campaigns;
        chartData.value = data.chart;
    } catch (error) {
        if (reqId === statsRequestSeq) {
            console.error('Failed to refresh dashboard stats:', error);
        }
    } finally {
        if (reqId === statsRequestSeq) {
            loadingStats.value = false;
        }
    }
};

const fetchQueue = async (page = 1, { silent = false } = {}) => {
    const reqId = ++listRequestSeq;
    if (!silent) {
        loadingList.value = true;
    }
    confirmTakeoverLeadId.value = null;
    try {
        const { data } = await axios.get(props.routes.callQueue, {
            params: {
                tab: activeTab.value,
                campaign_id: selectedCampaignId.value || undefined,
                attempts: attemptsFilter.value,
                assignee: activeTab.value !== 'today' ? assigneeFilter.value : undefined,
                today_status: activeTab.value === 'today' ? todayStatus.value : undefined,
                all_team: activeTab.value === 'today' && allTeamToday.value ? 1 : 0,
                search: searchQuery.value.trim() || undefined,
                only_my_campaigns: onlyMyCampaigns.value ? 1 : 0,
                page,
                per_page: 20,
            },
        });
        if (reqId !== listRequestSeq) return;
        if (data?.meta?.last_page > 0 && page > data.meta.last_page) {
            return await fetchQueue(data.meta.last_page, { silent });
        }
        queueRows.value = data.data;
        queueMeta.value = data.meta;
    } catch (error) {
        if (reqId === listRequestSeq) {
            console.error('Failed to load call queue:', error);
        }
    } finally {
        if (reqId === listRequestSeq) {
            loadingList.value = false;
        }
    }
};

const fetchRecentCalls = async (page = 1, { silent = false } = {}) => {
    const reqId = ++listRequestSeq;
    if (!silent) {
        loadingList.value = true;
    }
    try {
        const { data } = await axios.get(props.routes.recentCalls, {
            params: {
                campaign_id: selectedCampaignId.value || undefined,
                outcome: recentOutcomeFilter.value,
                days: recentDays.value || undefined,
                only_mine: onlyMineRecent.value ? 1 : 0,
                only_my_campaigns: onlyMyCampaigns.value ? 1 : 0,
                search: searchQuery.value.trim() || undefined,
                page,
                per_page: 20,
            },
        });
        if (reqId !== listRequestSeq) return;
        recentRows.value = data.data;
        recentMeta.value = data.meta;
        expandedRecentLeadIds.value = {};
    } catch (error) {
        if (reqId === listRequestSeq) {
            console.error('Failed to load recent calls:', error);
        }
    } finally {
        if (reqId === listRequestSeq) {
            loadingList.value = false;
        }
    }
};

const fetchCurrentList = async (page = 1, options = {}) => {
    if (isQueueTab.value) {
        await fetchQueue(page, options);
    } else {
        await fetchRecentCalls(page, options);
    }
};

const refreshAll = async (page = null, options = {}) => {
    const targetPage = page ?? currentMeta.value.current_page ?? 1;
    await Promise.all([fetchStats(), fetchCurrentList(targetPage, options)]);
};

const switchTab = async (tab) => {
    if (activeTab.value === tab) return;
    activeTab.value = tab;
    await fetchCurrentList(1);
};

const toggleCampaignFilter = async (campaignId) => {
    const idStr = String(campaignId);
    selectedCampaignId.value = selectedCampaignId.value === idStr ? '' : idStr;
    await Promise.all([fetchStats(), fetchCurrentList(1)]);
};

const clearCampaignFilter = async () => {
    selectedCampaignId.value = '';
    await Promise.all([fetchStats(), fetchCurrentList(1)]);
};

const onFilterChange = async () => {
    await fetchCurrentList(1);
};

const onMyCampaignsToggle = async () => {
    selectedCampaignId.value = '';
    await Promise.all([fetchStats(), fetchCurrentList(1)]);
};

const onSearchInput = () => {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        fetchCurrentList(1);
    }, 300);
};

const setChartDays = async (days) => {
    chartDays.value = days;
    await fetchStats();
};

const setChartScope = async (onlyMine) => {
    if (onlyMineChart.value === onlyMine) return;
    onlyMineChart.value = onlyMine;
    await fetchStats();
};

const hasMultipleRecentCalls = (call) => Array.isArray(call?.calls) && call.calls.length > 1;

const isRecentLeadExpanded = (leadId) => !!expandedRecentLeadIds.value[leadId];

const toggleRecentStack = (leadId) => {
    expandedRecentLeadIds.value = {
        ...expandedRecentLeadIds.value,
        [leadId]: !expandedRecentLeadIds.value[leadId],
    };
};

const hasDueOrOverdueCallback = (lead) => {
    return !!(lead?.next_callback && (lead.next_callback.is_overdue || lead.next_callback.is_today));
};

const setTodayStatus = async (status) => {
    if (todayStatus.value === status) return;
    todayStatus.value = status;
    await fetchQueue(1);
};

const setTodayScope = async (allTeam) => {
    if (allTeamToday.value === allTeam) return;
    allTeamToday.value = allTeam;
    await fetchQueue(1);
};

const setRecentDays = async (days) => {
    if (recentDays.value === days) return;
    recentDays.value = days;
    await fetchRecentCalls(1);
};

const setRecentScope = async (onlyMine) => {
    if (onlyMineRecent.value === onlyMine) return;
    onlyMineRecent.value = onlyMine;
    await fetchRecentCalls(1);
};

const openRecentToday = async () => {
    recentDays.value = '1';
    if (activeTab.value === 'recent') {
        await fetchRecentCalls(1);
    } else {
        await switchTab('recent');
    }
};

const resetRecentFilters = async () => {
    recentDays.value = '';
    onlyMineRecent.value = false;
    recentOutcomeFilter.value = 'all';
    await fetchRecentCalls(1);
};

const showCalledTodayEmptyAction = () => {
    todayStatus.value = 'called_today';
    fetchQueue(1);
};

const handleAssignLead = async (leadId, action = 'assign') => {
    if (busyAssignLeadIds.value[leadId]) return;
    busyAssignLeadIds.value = { ...busyAssignLeadIds.value, [leadId]: action };
    confirmTakeoverLeadId.value = null;

    try {
        const url = props.routes.assignLead.replace(':leadId', leadId);
        const { data } = await axios.post(url, { action });

        if (isQueueTab.value && data.lead) {
            const idx = queueRows.value.findIndex((row) => row.id === leadId);
            if (idx !== -1) {
                queueRows.value.splice(idx, 1, data.lead);
            }
        }

        await refreshAll(currentMeta.value.current_page, { silent: true });

        const messageMap = {
            assign: t('Assigned to you!'),
            takeover: t('Lead taken over!'),
            unassign: t('Assignment removed.'),
        };
        window.notyf?.open({
            type: 'success',
            message: messageMap[action] || t('Assigned to you!'),
            duration: 2200,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        if (error?.response?.status === 409 && error.response.data?.lead) {
            const idx = queueRows.value.findIndex((row) => row.id === leadId);
            if (idx !== -1) {
                queueRows.value.splice(idx, 1, error.response.data.lead);
            }
            const ownerName = error.response.data.assigned_to_name || t('A colleague');
            window.notyf?.open({
                type: 'warning',
                message: `${ownerName} ${t('already took this lead.')}`,
                duration: 2800,
                position: { x: 'right', y: 'bottom' },
                dismissible: true,
            });
            await fetchStats();
        } else {
            console.error('Error updating lead assignment:', error);
            window.notyf?.open({
                type: 'danger',
                message: t('Could not update assignment.'),
                duration: 2500,
                position: { x: 'right', y: 'bottom' },
                dismissible: true,
            });
        }
    } finally {
        const nextBusy = { ...busyAssignLeadIds.value };
        delete nextBusy[leadId];
        busyAssignLeadIds.value = nextBusy;
    }
};

const quickLogCall = async (leadId, outcome) => {
    if (busyLeadIds.value[leadId]) return;
    busyLeadIds.value = { ...busyLeadIds.value, [leadId]: outcome };

    try {
        const url = props.routes.logCall.replace(':leadId', leadId);
        const { data } = await axios.post(url, {
            outcome,
            complete_open_callbacks: activeTab.value === 'callbacks' || outcome === 'success',
        });

        let removedFromToday = false;
        if (isQueueTab.value && data.lead) {
            const idx = queueRows.value.findIndex((row) => row.id === leadId);
            if (idx !== -1) {
                if (activeTab.value === 'today') {
                    if (data.lead.is_reached || (todayStatus.value === 'pending' && outcome === 'failed' && !hasDueOrOverdueCallback(data.lead))) {
                        queueRows.value.splice(idx, 1);
                        removedFromToday = outcome === 'failed' && !data.lead.is_reached;
                    } else {
                        queueRows.value.splice(idx, 1, data.lead);
                    }
                } else if (activeTab.value === 'open' && data.lead.is_reached) {
                    queueRows.value.splice(idx, 1);
                } else if (activeTab.value === 'callbacks' && !data.lead.next_callback) {
                    queueRows.value.splice(idx, 1);
                } else {
                    queueRows.value.splice(idx, 1, data.lead);
                }
            }
        }

        await refreshAll(currentMeta.value.current_page, { silent: true });

        window.notyf?.open({
            type: 'success',
            message:
                outcome === 'success'
                    ? t('Call marked as reached!')
                    : (removedFromToday
                        ? t('Call attempt logged! Done for today.')
                        : `${t('Call attempt logged!')} (${data.lead?.attempts_count ?? ''})`),
            duration: 2200,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error logging call:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not save call activity.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } finally {
        const nextBusy = { ...busyLeadIds.value };
        delete nextBusy[leadId];
        busyLeadIds.value = nextBusy;
    }
};

const openLeadDrawer = (leadId) => {
    drawerLeadId.value = leadId;
    drawerOpen.value = true;
};

const handleDrawerUpdate = async () => {
    await refreshAll(currentMeta.value.current_page, { silent: true });
};

const handleLeadLost = async (lostLeadId) => {
    if (isQueueTab.value && lostLeadId) {
        queueRows.value = queueRows.value.filter((row) => row.id !== lostLeadId);
    }
    await refreshAll(currentMeta.value.current_page, { silent: true });
};

const goToPage = async (page) => {
    if (page < 1 || page > currentMeta.value.last_page || page === currentMeta.value.current_page) return;
    await fetchCurrentList(page);
};

const visiblePages = computed(() => {
    const total = currentMeta.value.last_page || 1;
    const current = currentMeta.value.current_page || 1;
    const pages = [];
    const start = Math.max(1, current - 2);
    const end = Math.min(total, current + 2);
    for (let i = start; i <= end; i++) {
        pages.push(i);
    }
    return pages;
});

onMounted(() => {
    showWelcomeBanner.value = !readTourSeen();
    window.addEventListener('sm-start-call-tour', onExternalStartTour);
    fetchQueue(1);
});

onBeforeUnmount(() => {
    window.removeEventListener('sm-start-call-tour', onExternalStartTour);
});
</script>

<template>
    <div class="call-dashboard">
        <!-- First-Visit Dismissible Guide Banner -->
        <div v-if="showWelcomeBanner" class="cd-welcome-banner mb-3">
            <div class="d-flex align-items-center gap-2 cd-min-w-0">
                <span class="cd-welcome-icon">
                    <i class="fas fa-compass"></i>
                </span>
                <div class="small text-body">
                    <strong>{{ t('New here?') }}</strong>
                    <span class="text-muted ms-1">{{ t('Start the 1-minute guided tour to see how calling & attempts work.') }}</span>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <button type="button" class="btn btn-sm btn-primary" @click="startTour">
                    <i class="fas fa-play me-1"></i>{{ t('Start Tour') }}
                </button>
                <button type="button" class="cd-subtle-btn" @click="markTourSeen">
                    {{ t('Close') }}
                </button>
            </div>
        </div>

        <!-- KPI Cards Row -->
        <div class="row g-3 mb-4" data-tour="kpi-cards">
            <div class="col-12 col-sm-6 col-xl-3 d-flex">
                <div
                    class="card flex-fill mb-0 cd-kpi-card"
                    :class="{ 'cd-kpi-card--active': activeTab === 'open' }"
                    role="button"
                    tabindex="0"
                    @click="switchTab('open')"
                    @keydown.enter="switchTab('open')"
                >
                    <div class="card-body p-3">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div class="cd-min-w-0">
                                <div class="cd-kpi-value">{{ summary.to_call_total }}</div>
                                <div class="cd-kpi-label">{{ t('Open Calls') }}</div>
                            </div>
                            <div class="cd-kpi-icon cd-kpi-icon--primary">
                                <i class="fas fa-phone-volume"></i>
                            </div>
                        </div>
                        <div class="cd-kpi-meta">
                            <span>{{ summary.to_call_never_tried }} {{ t('new') }}</span>
                            <span class="cd-dot">·</span>
                            <span :class="{ 'text-warning fw-semibold': summary.to_call_retry > 0 }">
                                {{ summary.to_call_retry }} {{ t('retry') }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3 d-flex">
                <div
                    class="card flex-fill mb-0 cd-kpi-card"
                    :class="{ 'cd-kpi-card--active': activeTab === 'recent' }"
                    role="button"
                    tabindex="0"
                    @click="openRecentToday"
                    @keydown.enter="openRecentToday"
                >
                    <div class="card-body p-3">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div class="cd-min-w-0">
                                <div class="cd-kpi-value">{{ summary.calls_today_total }}</div>
                                <div class="cd-kpi-label">{{ t('Called Today') }}</div>
                            </div>
                            <div class="cd-kpi-icon cd-kpi-icon--info">
                                <i class="fas fa-headset"></i>
                            </div>
                        </div>
                        <div class="cd-kpi-meta">
                            <span class="text-success fw-semibold">{{ summary.calls_today_successful }} {{ t('reached') }}</span>
                            <span class="cd-dot">·</span>
                            <span>{{ t('Mine') }}: {{ summary.calls_today_mine }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3 d-flex">
                <div
                    class="card flex-fill mb-0 cd-kpi-card"
                    :class="{ 'cd-kpi-card--active': activeTab === 'reached' }"
                    role="button"
                    tabindex="0"
                    @click="switchTab('reached')"
                    @keydown.enter="switchTab('reached')"
                >
                    <div class="card-body p-3">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div class="cd-min-w-0">
                                <div class="cd-kpi-value">{{ summary.reached_total }}</div>
                                <div class="cd-kpi-label">{{ t('Successfully Reached') }}</div>
                            </div>
                            <div class="cd-kpi-icon cd-kpi-icon--success">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="cd-kpi-meta">
                            <span class="text-success fw-semibold">{{ summary.reach_rate }}%</span>
                            <span>{{ t('of') }} {{ summary.total_phone_leads }} {{ t('Leads') }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3 d-flex">
                <div
                    class="card flex-fill mb-0 cd-kpi-card"
                    :class="{ 'cd-kpi-card--active': activeTab === 'callbacks' }"
                    role="button"
                    tabindex="0"
                    @click="switchTab('callbacks')"
                    @keydown.enter="switchTab('callbacks')"
                >
                    <div class="card-body p-3">
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div class="cd-min-w-0">
                                <div class="cd-kpi-value">{{ summary.callbacks_total }}</div>
                                <div class="cd-kpi-label">{{ t('Callbacks') }}</div>
                            </div>
                            <div class="cd-kpi-icon cd-kpi-icon--warning">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="cd-kpi-meta">
                            <template v-if="summary.callbacks_overdue > 0">
                                <span class="text-danger fw-semibold">
                                    {{ summary.callbacks_overdue }} {{ t('overdue') }}
                                </span>
                                <span class="cd-dot">·</span>
                            </template>
                            <span>{{ summary.callbacks_due_today }} {{ t('due today') }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Campaigns Breakdown + Call Activity Chart Row -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-xl-7 d-flex">
                <div class="card flex-fill w-100 mb-0" data-tour="campaign-overview">
                    <div class="cd-card-header">
                        <div class="cd-min-w-0">
                            <h5 class="card-title mb-0">{{ t('Campaign Overview') }}</h5>
                            <div class="text-muted small text-truncate">
                                {{ t('Click a campaign to filter the call list below') }}
                            </div>
                        </div>
                        <button
                            v-if="selectedCampaignId"
                            type="button"
                            class="cd-subtle-btn flex-shrink-0"
                            @click="clearCampaignFilter"
                        >
                            <i class="fas fa-times"></i>
                            <span>{{ t('Show all') }}</span>
                        </button>
                    </div>

                    <div class="card-body p-0">
                        <div v-if="!campaigns.length" class="p-4 text-center text-muted">
                            <i class="fas fa-bullhorn fa-lg mb-2 d-block opacity-50"></i>
                            {{ t('No active campaigns with a Phone Call stage found.') }}
                        </div>

                        <div v-else class="cd-campaign-scroll">
                            <table class="table table-hover table-sm align-middle mb-0 cd-campaign-table">
                                <colgroup>
                                    <col style="width: 46%;">
                                    <col style="width: 14%;">
                                    <col style="width: 14%;">
                                    <col style="width: 26%;">
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th>{{ t('Campaign') }}</th>
                                        <th class="text-center">{{ t('Open') }}</th>
                                        <th class="text-center">{{ t('Reached') }}</th>
                                        <th>{{ t('Progress') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="camp in campaigns"
                                        :key="camp.id"
                                        role="button"
                                        :class="{ 'cd-camp-selected': String(selectedCampaignId) === String(camp.id) }"
                                        @click="toggleCampaignFilter(camp.id)"
                                    >
                                        <td>
                                            <div class="d-flex align-items-center gap-2 min-w-0">
                                                <span
                                                    class="cd-camp-swatch"
                                                    :style="{ backgroundColor: campaignDotColor(camp.id) }"
                                                    aria-hidden="true"
                                                ></span>
                                                <div class="fw-semibold text-truncate" :title="camp.name">
                                                    {{ camp.name }}
                                                </div>
                                            </div>
                                            <div v-if="camp.stage_name" class="small text-muted d-flex align-items-center gap-1 text-truncate">
                                                <span
                                                    class="cd-stage-dot"
                                                    :style="{ backgroundColor: camp.stage_color || '#3F80EA' }"
                                                ></span>
                                                <span class="text-truncate">{{ camp.stage_name }}</span>
                                            </div>
                                        </td>
                                        <td class="text-center cd-num">
                                            <span class="badge" :class="camp.open_leads > 0 ? 'badge-soft-warning' : 'badge-soft-secondary'">
                                                {{ camp.open_leads }}
                                            </span>
                                        </td>
                                        <td class="text-center cd-num">
                                            <span class="badge badge-soft-success">{{ camp.reached_leads }}</span>
                                        </td>
                                        <td :title="`${camp.total_attempts} ${t('Attempts')}`">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="progress flex-grow-1" style="height: 6px;">
                                                    <div
                                                        class="progress-bar bg-success"
                                                        role="progressbar"
                                                        :style="{ width: camp.progress_percent + '%' }"
                                                        :aria-valuenow="camp.progress_percent"
                                                        aria-valuemin="0"
                                                        aria-valuemax="100"
                                                    ></div>
                                                </div>
                                                <span class="small text-muted cd-num" style="width: 34px; text-align: right;">
                                                    {{ camp.progress_percent }}%
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-xl-5 d-flex">
                <div class="card flex-fill w-100 mb-0" data-tour="call-stats">
                    <div class="cd-card-header">
                        <div class="cd-min-w-0">
                            <h5 class="card-title mb-0">{{ t('Call Statistics') }}</h5>
                            <div class="text-muted small text-truncate cd-num">
                                {{ chartPeriodTotal }} {{ t('calls in last') }} {{ chartDays }} {{ t('days') }}
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                            <div class="cd-segmented" role="group" :aria-label="t('Call Statistics')">
                                <button
                                    v-for="d in [7, 14, 30]"
                                    :key="d"
                                    type="button"
                                    class="cd-segmented-btn cd-num"
                                    :class="{ 'cd-segmented-btn--active': chartDays === d }"
                                    @click="setChartDays(d)"
                                >
                                    {{ d }}{{ t('days_short') }}
                                </button>
                            </div>
                            <div class="cd-segmented" role="group">
                                <button
                                    type="button"
                                    class="cd-segmented-btn"
                                    :class="{ 'cd-segmented-btn--active': !onlyMineChart }"
                                    @click="setChartScope(false)"
                                >
                                    {{ t('All') }}
                                </button>
                                <button
                                    type="button"
                                    class="cd-segmented-btn"
                                    :class="{ 'cd-segmented-btn--active': onlyMineChart }"
                                    @click="setChartScope(true)"
                                >
                                    {{ t('Mine') }}
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-3">
                        <CallActivityChart :chart-data="chartData" />
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Call List Card -->
        <div class="card mb-0">
            <!-- Header row -->
            <div class="cd-card-header border-bottom-0 pb-2">
                <div class="d-flex flex-wrap align-items-center gap-2 cd-min-w-0">
                    <h5 class="card-title mb-0">{{ t('Call List') }}</h5>
                    <span
                        v-if="selectedCampaignName"
                        class="badge d-inline-flex align-items-center gap-1"
                        :style="campaignChipStyle(selectedCampaignId)"
                    >
                        <span class="text-truncate" style="max-width: 200px;">{{ selectedCampaignName }}</span>
                        <button
                            type="button"
                            class="btn-close btn-close-white"
                            style="font-size: 0.55rem;"
                            :aria-label="t('Show all campaigns')"
                            @click="clearCampaignFilter"
                        ></button>
                    </span>
                </div>

                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <div v-if="hasAssignedCampaigns" class="form-check form-switch mb-0 me-1">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="onlyMyCampaignsSwitch"
                            v-model="onlyMyCampaigns"
                            @change="onMyCampaignsToggle"
                        >
                        <label class="form-check-label small text-nowrap" for="onlyMyCampaignsSwitch">
                            {{ t('Only my campaigns') }}
                        </label>
                    </div>
                    <button
                        type="button"
                        class="cd-subtle-btn"
                        @click="startTour"
                        :title="t('Start guided tour')"
                    >
                        <i class="fas fa-question-circle text-primary"></i>
                        <span>{{ t('Guided Tour') }}</span>
                    </button>
                    <button
                        type="button"
                        class="cd-icon-btn"
                        :disabled="loadingList || loadingStats"
                        @click="refreshAll()"
                        :title="t('Refresh')"
                        :aria-label="t('Refresh')"
                    >
                        <i class="fas fa-sync-alt" :class="{ 'fa-spin': loadingList || loadingStats }"></i>
                    </button>
                </div>
            </div>

            <!-- Dedicated Underline Tabs (no negative margins, zero overlap) -->
            <div class="cd-tabs" role="tablist" data-tour="call-tabs">
                <button
                    type="button"
                    role="tab"
                    class="cd-tab"
                    :class="{ 'cd-tab--active': activeTab === 'today' }"
                    @click="switchTab('today')"
                >
                    <i class="fas fa-calendar-check"></i>
                    <span>{{ t('To Do Today') }}</span>
                    <span
                        class="cd-tab-count"
                        :class="activeTab === 'today' || summary.to_do_today_total > 0 ? 'cd-tab-count--primary' : ''"
                    >
                        {{ summary.to_do_today_total }}
                    </span>
                </button>

                <button
                    type="button"
                    role="tab"
                    class="cd-tab"
                    :class="{ 'cd-tab--active': activeTab === 'open' }"
                    @click="switchTab('open')"
                >
                    <i class="fas fa-phone-alt"></i>
                    <span>{{ t('To Call') }}</span>
                    <span class="cd-tab-count" :class="activeTab === 'open' ? 'cd-tab-count--primary' : ''">
                        {{ summary.to_call_total }}
                    </span>
                </button>

                <button
                    type="button"
                    role="tab"
                    class="cd-tab"
                    :class="{ 'cd-tab--active': activeTab === 'callbacks' }"
                    @click="switchTab('callbacks')"
                >
                    <i class="fas fa-clock"></i>
                    <span>{{ t('Callbacks') }}</span>
                    <span
                        class="cd-tab-count"
                        :class="summary.callbacks_overdue > 0 ? 'cd-tab-count--danger' : (activeTab === 'callbacks' ? 'cd-tab-count--primary' : '')"
                    >
                        {{ summary.callbacks_total }}
                    </span>
                </button>

                <button
                    type="button"
                    role="tab"
                    class="cd-tab"
                    :class="{ 'cd-tab--active': activeTab === 'reached' }"
                    @click="switchTab('reached')"
                >
                    <i class="fas fa-check-circle"></i>
                    <span>{{ t('Reached') }}</span>
                    <span class="cd-tab-count" :class="activeTab === 'reached' ? 'cd-tab-count--success' : ''">
                        {{ summary.reached_total }}
                    </span>
                </button>

                <button
                    type="button"
                    role="tab"
                    class="cd-tab"
                    :class="{ 'cd-tab--active': activeTab === 'recent' }"
                    @click="switchTab('recent')"
                >
                    <i class="fas fa-history"></i>
                    <span>{{ t('Recently Called') }}</span>
                    <span class="cd-tab-count" :class="activeTab === 'recent' ? 'cd-tab-count--primary' : ''">
                        {{ summary.calls_today_total }} {{ t('today') }}
                    </span>
                </button>
            </div>

            <!-- Unified Filter Toolbar -->
            <div class="cd-toolbar" data-tour="call-toolbar">
                <div class="cd-toolbar-search">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white border-end-0 text-muted">
                            <i class="fas fa-search"></i>
                        </span>
                        <input
                            type="search"
                            class="form-control border-start-0 ps-0"
                            v-model="searchQuery"
                            @input="onSearchInput"
                            :placeholder="t('Search by name, company, phone or email...')"
                        >
                    </div>
                </div>

                <div class="cd-toolbar-select">
                    <select class="form-select form-select-sm" v-model="selectedCampaignId" @change="refreshAll(1)">
                        <option value="">{{ t('All Campaigns') }}</option>
                        <option v-for="camp in campaigns" :key="camp.id" :value="String(camp.id)">
                            {{ camp.name }} ({{ camp.open_leads }})
                        </option>
                    </select>
                </div>

                <template v-if="isQueueTab">
                    <div class="cd-toolbar-select">
                        <select class="form-select form-select-sm" v-model="attemptsFilter" @change="onFilterChange">
                            <option value="all">{{ t('All Attempts') }}</option>
                            <option value="none">{{ t('Never called (0)') }}</option>
                            <option value="1_2">{{ t('1–2 Attempts') }}</option>
                            <option value="3_plus">{{ t('3+ Attempts') }}</option>
                        </select>
                    </div>

                    <template v-if="activeTab === 'today'">
                        <div class="cd-segmented" role="group" :aria-label="t('To Do Today')">
                            <button
                                type="button"
                                class="cd-segmented-btn"
                                :class="{ 'cd-segmented-btn--active': todayStatus === 'pending' }"
                                @click="setTodayStatus('pending')"
                            >
                                {{ t('Pending') }}
                                <span class="cd-num opacity-75">({{ todayPendingCount }})</span>
                            </button>
                            <button
                                type="button"
                                class="cd-segmented-btn"
                                :class="{ 'cd-segmented-btn--active': todayStatus === 'called_today' }"
                                @click="setTodayStatus('called_today')"
                            >
                                {{ t('Called today') }}
                                <span class="cd-num opacity-75">({{ todayCalledCount }})</span>
                            </button>
                        </div>

                        <div class="cd-segmented" role="group" :aria-label="t('Assigned')">
                            <button
                                type="button"
                                class="cd-segmented-btn"
                                :class="{ 'cd-segmented-btn--active': !allTeamToday }"
                                @click="setTodayScope(false)"
                            >
                                {{ t('Mine') }}
                            </button>
                            <button
                                type="button"
                                class="cd-segmented-btn"
                                :class="{ 'cd-segmented-btn--active': allTeamToday }"
                                @click="setTodayScope(true)"
                            >
                                {{ t('All team') }}
                            </button>
                        </div>
                    </template>

                    <div v-else class="cd-toolbar-select">
                        <select class="form-select form-select-sm" v-model="assigneeFilter" @change="onFilterChange">
                            <option value="all">{{ t('All Assignees') }}</option>
                            <option value="unassigned">{{ t('Unassigned') }}</option>
                            <option value="mine">{{ t('Assigned to me') }}</option>
                        </select>
                    </div>
                </template>

                <template v-else>
                    <div class="cd-toolbar-select">
                        <select class="form-select form-select-sm" v-model="recentOutcomeFilter" @change="onFilterChange">
                            <option value="all">{{ t('All Outcomes') }}</option>
                            <option value="success">{{ t('Reached') }}</option>
                            <option value="failed">{{ t('Not reached') }}</option>
                        </select>
                    </div>

                    <div class="cd-segmented" role="group" :aria-label="t('Time')">
                        <button
                            type="button"
                            class="cd-segmented-btn"
                            :class="{ 'cd-segmented-btn--active': recentDays === '1' }"
                            @click="setRecentDays('1')"
                        >
                            {{ t('Today') }}
                        </button>
                        <button
                            type="button"
                            class="cd-segmented-btn cd-num"
                            :class="{ 'cd-segmented-btn--active': recentDays === '7' }"
                            @click="setRecentDays('7')"
                        >
                            7{{ t('days_short') }}
                        </button>
                        <button
                            type="button"
                            class="cd-segmented-btn cd-num"
                            :class="{ 'cd-segmented-btn--active': recentDays === '30' }"
                            @click="setRecentDays('30')"
                        >
                            30{{ t('days_short') }}
                        </button>
                        <button
                            type="button"
                            class="cd-segmented-btn"
                            :class="{ 'cd-segmented-btn--active': recentDays === '' }"
                            @click="setRecentDays('')"
                        >
                            {{ t('All') }}
                        </button>
                    </div>

                    <div class="cd-segmented" role="group" :aria-label="t('Called by')">
                        <button
                            type="button"
                            class="cd-segmented-btn"
                            :class="{ 'cd-segmented-btn--active': !onlyMineRecent }"
                            @click="setRecentScope(false)"
                        >
                            {{ t('All') }}
                        </button>
                        <button
                            type="button"
                            class="cd-segmented-btn"
                            :class="{ 'cd-segmented-btn--active': onlyMineRecent }"
                            @click="setRecentScope(true)"
                        >
                            {{ t('Mine') }}
                        </button>
                    </div>
                </template>

                <div v-if="!loadingList" class="cd-toolbar-count cd-num">
                    {{ currentMeta.total }} {{ t('entries') }}
                </div>
            </div>

            <!-- Table Area (flush inside card) -->
            <div class="card-body p-0" data-tour="call-table">
                <!-- Skeleton Loading State -->
                <div v-if="loadingList" class="table-responsive">
                    <table class="table align-middle mb-0 cd-table">
                        <thead>
                            <tr v-if="isQueueTab">
                                <th>{{ t('Contact') }}</th>
                                <th>{{ t('Phone') }}</th>
                                <th>{{ t('Campaign') }}</th>
                                <th>{{ t('Attempts & Status') }}</th>
                                <th>{{ t('Assigned') }}</th>
                                <th class="text-end">{{ t('Actions') }}</th>
                            </tr>
                            <tr v-else>
                                <th>{{ t('Time') }}</th>
                                <th>{{ t('Contact') }}</th>
                                <th>{{ t('Campaign') }}</th>
                                <th>{{ t('Outcome') }}</th>
                                <th>{{ t('Note') }}</th>
                                <th>{{ t('Called by') }}</th>
                                <th class="text-end">{{ t('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="n in 6" :key="n">
                                <template v-if="isQueueTab">
                                    <td><span class="cd-skeleton" style="width: 72%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 65%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 80%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 60%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 72%;"></span></td>
                                    <td class="text-end"><span class="cd-skeleton ms-auto" style="width: 170px;"></span></td>
                                </template>
                                <template v-else>
                                    <td><span class="cd-skeleton" style="width: 78%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 72%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 76%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 64%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 70%;"></span></td>
                                    <td><span class="cd-skeleton" style="width: 68%;"></span></td>
                                    <td class="text-end"><span class="cd-skeleton ms-auto" style="width: 74px;"></span></td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Call Queue Table (To Do Today / To Call / Callbacks / Reached) -->
                <template v-else-if="isQueueTab">
                    <div v-if="!queueRows.length" class="text-center py-5 px-3 text-muted">
                        <template v-if="activeTab === 'today'">
                            <template v-if="todayStatus === 'called_today'">
                                <i class="fas fa-history fa-2x mb-2 opacity-50"></i>
                                <p class="mb-2 fw-semibold text-body">{{ t('No follow-up leads called today yet.') }}</p>
                                <button
                                    type="button"
                                    class="btn btn-sm cd-btn-details"
                                    @click="setTodayStatus('pending')"
                                >
                                    <i class="fas fa-arrow-left"></i>
                                    <span>{{ t('Back to Pending') }}</span>
                                </button>
                            </template>
                            <template v-else>
                                <i class="fas fa-check-circle fa-2x mb-2 text-success opacity-75"></i>
                                <p class="mb-1 fw-semibold text-body">{{ t('All caught up for today!') }}</p>
                                <small class="d-block mb-3">
                                    <template v-if="todayCalledCount > 0">
                                        {{ todayCalledCount }} {{ t('follow-up leads were already called today.') }}
                                    </template>
                                    <template v-else>
                                        {{ t('No pending follow-ups or assigned calls for today. Pick new leads from To Call.') }}
                                    </template>
                                </small>
                                <div class="d-inline-flex flex-wrap justify-content-center gap-2">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-primary"
                                        @click="switchTab('open')"
                                    >
                                        <i class="fas fa-phone-alt me-1"></i>{{ t('Browse To Call') }}
                                    </button>
                                    <button
                                        v-if="todayCalledCount > 0"
                                        type="button"
                                        class="btn btn-sm cd-btn-details"
                                        @click="showCalledTodayEmptyAction"
                                    >
                                        <i class="fas fa-history"></i>
                                        <span>{{ t('Called today') }} ({{ todayCalledCount }})</span>
                                    </button>
                                </div>
                            </template>
                        </template>
                        <template v-else>
                            <i class="fas fa-check-circle fa-2x mb-2 text-success opacity-75"></i>
                            <p class="mb-1 fw-semibold text-body">{{ t('No leads match the current view.') }}</p>
                            <small v-if="activeTab === 'open'">
                                {{ t('Everything in the selected filter has been reached, or no Phone Call stage is configured yet.') }}
                            </small>
                        </template>
                    </div>

                    <div v-else class="table-responsive">
                        <table class="table table-hover align-middle mb-0 cd-table cd-table--queue">
                            <colgroup>
                                <col class="cd-col-contact">
                                <col class="cd-col-phone">
                                <col class="cd-col-campaign">
                                <col class="cd-col-status">
                                <col class="cd-col-assigned">
                                <col class="cd-col-actions">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>{{ t('Contact') }}</th>
                                    <th>{{ t('Phone') }}</th>
                                    <th>{{ t('Campaign') }}</th>
                                    <th>{{ t('Attempts & Status') }}</th>
                                    <th>{{ t('Assigned') }}</th>
                                    <th class="text-end">{{ t('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(lead, rowIdx) in queueRows"
                                    :key="lead.id"
                                    :class="{
                                        'cd-row-reached': lead.is_reached && activeTab !== 'reached',
                                        'cd-row-assigned-other': lead.assigned_to && !lead.assigned_to.is_me && activeTab === 'open',
                                        'cd-row-called-today': activeTab === 'today' && lead.called_today && !hasDueOrOverdueCallback(lead),
                                    }"
                                >
                                    <td>
                                        <div class="d-flex align-items-center gap-2 cd-min-w-0">
                                            <a
                                                href="#"
                                                class="fw-semibold text-body text-decoration-none text-truncate"
                                                :title="lead.contact?.fullname || t('Unnamed Contact')"
                                                @click.prevent="openLeadDrawer(lead.id)"
                                            >
                                                {{ lead.contact?.fullname || t('Unnamed Contact') }}
                                            </a>
                                            <span v-if="lead.is_unsubscribed" class="badge bg-danger flex-shrink-0">
                                                Unsubscribed
                                            </span>
                                        </div>
                                        <div
                                            v-if="lead.contact?.company_name"
                                            class="small text-muted text-truncate"
                                            :title="lead.contact.company_name"
                                        >
                                            <i class="fas fa-building me-1 opacity-75"></i>{{ lead.contact.company_name }}
                                        </div>
                                        <div
                                            v-if="lead.preferred_contact_method"
                                            class="small text-success text-truncate mt-1"
                                        >
                                            <i class="fas fa-star me-1" style="font-size: 0.7rem;"></i>
                                            {{ preferredLabel(lead.preferred_contact_method) }}
                                            <span v-if="lead.preferred_contact_time" class="text-muted">
                                                · {{ lead.preferred_contact_time }}
                                            </span>
                                        </div>
                                    </td>

                                    <td>
                                        <a
                                            v-if="lead.contact?.phone"
                                            :href="`tel:${lead.contact.phone}`"
                                            class="fw-semibold d-block text-truncate cd-num"
                                            :title="lead.contact.phone"
                                        >
                                            <i class="fas fa-phone-alt me-1 small"></i>{{ lead.contact.phone }}
                                        </a>
                                        <span v-else class="small text-danger d-block">
                                            <i class="fas fa-phone-slash me-1"></i>{{ t('No phone') }}
                                        </span>
                                        <span
                                            v-if="lead.contact?.email"
                                            class="small text-muted d-block text-truncate"
                                            :title="lead.contact.email"
                                        >
                                            {{ lead.contact.email }}
                                        </span>
                                    </td>

                                    <td>
                                        <span
                                            v-if="lead.campaign"
                                            class="badge cd-campaign-pill"
                                            :style="campaignPillStyle(lead.campaign.id)"
                                            :title="lead.campaign.name"
                                        >
                                            {{ lead.campaign.name }}
                                        </span>
                                        <div
                                            v-if="lead.stage"
                                            class="small text-muted mt-1 d-flex align-items-center gap-1 text-truncate"
                                            :title="lead.stage.name"
                                        >
                                            <span
                                                class="cd-stage-dot"
                                                :style="{ backgroundColor: lead.stage.color || '#3F80EA' }"
                                            ></span>
                                            <span class="text-truncate">{{ lead.stage.name }}</span>
                                        </div>
                                    </td>

                                    <td>
                                        <div class="d-flex flex-wrap align-items-center gap-1">
                                            <span class="badge cd-num" :class="attemptBadgeClass(lead)">
                                                {{ lead.attempts_count }}
                                                {{ lead.attempts_count === 1 ? t('Attempt') : t('Attempts') }}
                                            </span>
                                            <span v-if="lead.is_reached" class="badge badge-soft-success">
                                                <i class="fas fa-check me-1"></i>{{ t('Reached') }}
                                            </span>
                                            <span
                                                v-if="activeTab === 'today' && lead.called_today"
                                                class="badge badge-soft-secondary"
                                            >
                                                {{ t('Called today') }}
                                            </span>
                                        </div>

                                        <div v-if="lead.last_call" class="small text-muted text-truncate mt-1 cd-num">
                                            {{ t('Last') }}: {{ formatShortDateTime(lead.last_call.date) }}
                                            <span v-if="lead.last_call.user_name">· {{ lead.last_call.user_name }}</span>
                                        </div>
                                        <div
                                            v-if="lead.last_call?.note"
                                            class="small text-muted fst-italic text-truncate"
                                            :title="lead.last_call.note"
                                        >
                                            "{{ lead.last_call.note }}"
                                        </div>
                                        <div
                                            v-if="lead.next_callback"
                                            class="small text-truncate cd-num"
                                            :class="lead.next_callback.is_overdue ? 'text-danger fw-semibold' : 'text-info'"
                                        >
                                            <i class="fas fa-clock me-1"></i>{{ formatShortDateTime(lead.next_callback.date) }}
                                        </div>
                                    </td>

                                    <td>
                                        <div class="cd-assigned-cell">
                                            <template v-if="!lead.assigned_to">
                                                <button
                                                    v-if="canManageActivities"
                                                    type="button"
                                                    class="cd-assign-btn"
                                                    :disabled="!!busyAssignLeadIds[lead.id]"
                                                    @click="handleAssignLead(lead.id, 'assign')"
                                                    :title="t('Assign this call to yourself')"
                                                >
                                                    <span
                                                        v-if="busyAssignLeadIds[lead.id] === 'assign'"
                                                        class="spinner-border spinner-border-sm"
                                                    ></span>
                                                    <i v-else class="fas fa-user-plus"></i>
                                                    <span>{{ t('Assign to me') }}</span>
                                                </button>
                                                <span v-else class="small text-muted">—</span>
                                            </template>

                                            <template v-else-if="lead.assigned_to.is_me">
                                                <div class="cd-assignee-pill cd-assignee-pill--me" :title="lead.assigned_to.name">
                                                    <span class="cd-assignee-avatar cd-assignee-avatar--me" aria-hidden="true">
                                                        {{ lead.assigned_to.initials }}
                                                    </span>
                                                    <span class="cd-assignee-name">{{ t('You') }}</span>
                                                    <button
                                                        v-if="canManageActivities"
                                                        type="button"
                                                        class="cd-unassign-btn"
                                                        :disabled="!!busyAssignLeadIds[lead.id]"
                                                        @click="handleAssignLead(lead.id, 'unassign')"
                                                        :title="t('Unassign')"
                                                        :aria-label="t('Unassign')"
                                                    >
                                                        <span
                                                            v-if="busyAssignLeadIds[lead.id] === 'unassign'"
                                                            class="spinner-border spinner-border-sm"
                                                        ></span>
                                                        <i v-else class="fas fa-times"></i>
                                                    </button>
                                                </div>
                                            </template>

                                            <template v-else>
                                                <div class="cd-assignee-stack">
                                                    <div class="cd-assignee-pill cd-assignee-pill--other" :title="lead.assigned_to.name">
                                                        <span class="cd-assignee-avatar cd-assignee-avatar--other" aria-hidden="true">
                                                            {{ lead.assigned_to.initials }}
                                                        </span>
                                                        <span class="cd-assignee-name">{{ lead.assigned_to.name }}</span>
                                                    </div>

                                                    <template v-if="canManageActivities">
                                                        <div
                                                            v-if="confirmTakeoverLeadId === lead.id"
                                                            class="cd-takeover-confirm"
                                                        >
                                                            <span class="small text-muted">{{ t('Take over?') }}</span>
                                                            <button
                                                                type="button"
                                                                class="cd-takeover-yes"
                                                                :disabled="!!busyAssignLeadIds[lead.id]"
                                                                @click="handleAssignLead(lead.id, 'takeover')"
                                                            >
                                                                {{ t('Yes') }}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                class="cd-takeover-cancel"
                                                                @click="confirmTakeoverLeadId = null"
                                                            >
                                                                {{ t('Cancel') }}
                                                            </button>
                                                        </div>
                                                        <button
                                                            v-else
                                                            type="button"
                                                            class="cd-takeover-trigger"
                                                            :disabled="!!busyAssignLeadIds[lead.id]"
                                                            @click="confirmTakeoverLeadId = lead.id"
                                                            :title="`${t('Assigned to')} ${lead.assigned_to.name} — ${t('Take over')}`"
                                                        >
                                                            <i class="fas fa-exchange-alt"></i>
                                                            <span>{{ t('Take over') }}</span>
                                                        </button>
                                                    </template>
                                                </div>
                                            </template>
                                        </div>
                                    </td>

                                    <td class="text-end">
                                        <div class="cd-actions" :data-tour="rowIdx === 0 ? 'call-actions' : null">
                                            <template v-if="canManageActivities">
                                                <button
                                                    type="button"
                                                    class="btn btn-sm cd-btn-retry"
                                                    :disabled="!!busyLeadIds[lead.id]"
                                                    @click="quickLogCall(lead.id, 'failed')"
                                                    :title="t('Log unsuccessful call attempt')"
                                                >
                                                    <span
                                                        v-if="busyLeadIds[lead.id] === 'failed'"
                                                        class="spinner-border spinner-border-sm"
                                                    ></span>
                                                    <i v-else class="fas fa-phone-slash"></i>
                                                    <span>{{ t('Not reached') }}</span>
                                                    <span class="cd-btn-count cd-num">
                                                        {{ lead.failed_attempts_count }}
                                                    </span>
                                                </button>

                                                <button
                                                    type="button"
                                                    class="btn btn-sm"
                                                    :class="lead.is_reached ? 'cd-btn-reached-soft' : 'btn-success cd-btn-reached'"
                                                    :disabled="!!busyLeadIds[lead.id]"
                                                    @click="quickLogCall(lead.id, 'success')"
                                                    :title="t('Log successful call')"
                                                >
                                                    <span
                                                        v-if="busyLeadIds[lead.id] === 'success'"
                                                        class="spinner-border spinner-border-sm"
                                                    ></span>
                                                    <i v-else class="fas fa-check"></i>
                                                    <span>{{ t('Reached') }}</span>
                                                </button>
                                            </template>

                                            <button
                                                type="button"
                                                class="btn btn-sm cd-btn-details"
                                                :data-tour="rowIdx === 0 ? 'call-details-btn' : null"
                                                @click="openLeadDrawer(lead.id)"
                                                :title="t('Notes, callbacks & history')"
                                            >
                                                <i class="fas fa-info-circle"></i>
                                                <span>{{ t('Details') }}</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <!-- Recent Calls Log Table -->
                <template v-else>
                    <div v-if="!recentRows.length" class="text-center py-5 px-3 text-muted">
                        <i class="fas fa-history fa-2x mb-2 opacity-50"></i>
                        <p class="mb-2 fw-semibold text-body">
                            {{ (recentDays || onlyMineRecent || recentOutcomeFilter !== 'all') ? t('No calls match the selected filter.') : t('No recent calls recorded yet.') }}
                        </p>
                        <button
                            v-if="recentDays || onlyMineRecent || recentOutcomeFilter !== 'all'"
                            type="button"
                            class="btn btn-sm cd-btn-details"
                            @click="resetRecentFilters"
                        >
                            <i class="fas fa-times"></i>
                            <span>{{ t('Show all recent calls') }}</span>
                        </button>
                    </div>

                    <div v-else class="table-responsive">
                        <table class="table table-hover align-middle mb-0 cd-table cd-table--recent">
                            <colgroup>
                                <col style="width: 15%;">
                                <col style="width: 21%;">
                                <col style="width: 15%;">
                                <col style="width: 15%;">
                                <col style="width: 14%;">
                                <col style="width: 10%;">
                                <col style="width: 10%;">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>{{ t('Time') }}</th>
                                    <th>{{ t('Contact') }}</th>
                                    <th>{{ t('Campaign') }}</th>
                                    <th>{{ t('Outcome') }}</th>
                                    <th>{{ t('Note') }}</th>
                                    <th>{{ t('Called by') }}</th>
                                    <th class="text-end">{{ t('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template v-for="call in recentRows" :key="call.lead_id">
                                    <tr
                                        :class="{
                                            'cd-row-expandable': hasMultipleRecentCalls(call),
                                            'cd-row-expanded': hasMultipleRecentCalls(call) && isRecentLeadExpanded(call.lead_id),
                                        }"
                                        @click="hasMultipleRecentCalls(call) && toggleRecentStack(call.lead_id)"
                                    >
                                        <td class="text-nowrap small text-muted cd-num">
                                            <div class="d-inline-flex align-items-center gap-2">
                                                <button
                                                    v-if="hasMultipleRecentCalls(call)"
                                                    type="button"
                                                    class="cd-stack-toggle"
                                                    :class="{ 'is-open': isRecentLeadExpanded(call.lead_id) }"
                                                    :aria-expanded="isRecentLeadExpanded(call.lead_id)"
                                                    :title="isRecentLeadExpanded(call.lead_id) ? t('Hide attempts') : t('Show all attempts')"
                                                    @click.stop="toggleRecentStack(call.lead_id)"
                                                >
                                                    <i class="fas fa-chevron-right"></i>
                                                </button>
                                                <span v-else class="cd-stack-spacer" aria-hidden="true"></span>
                                                <span>{{ formatDateTime(call.start_date) }}</span>
                                            </div>
                                        </td>
                                        <td>
                                            <a
                                                href="#"
                                                class="fw-semibold text-body text-decoration-none d-block text-truncate"
                                                :title="call.contact?.fullname || t('Unnamed Contact')"
                                                @click.prevent.stop="openLeadDrawer(call.lead_id)"
                                            >
                                                {{ call.contact?.fullname || t('Unnamed Contact') }}
                                            </a>
                                            <a
                                                v-if="call.contact?.phone"
                                                :href="`tel:${call.contact.phone}`"
                                                class="small d-block text-truncate cd-num"
                                                @click.stop
                                            >
                                                {{ call.contact.phone }}
                                            </a>
                                        </td>
                                        <td>
                                            <span
                                                v-if="call.campaign"
                                                class="badge cd-campaign-pill"
                                                :style="campaignPillStyle(call.campaign.id)"
                                                :title="call.campaign.name"
                                            >
                                                {{ call.campaign.name }}
                                            </span>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-1 flex-wrap">
                                                <span
                                                    v-if="call.outcome === 'success'"
                                                    class="badge badge-soft-success"
                                                >
                                                    <i class="fas fa-check me-1"></i>{{ t('Reached') }}
                                                </span>
                                                <span
                                                    v-else-if="call.outcome === 'failed'"
                                                    class="badge badge-soft-warning"
                                                >
                                                    <i class="fas fa-phone-slash me-1"></i>{{ t('Not reached') }}
                                                </span>
                                                <span v-else class="badge badge-soft-secondary">
                                                    {{ t('Call') }}
                                                </span>
                                                <button
                                                    v-if="hasMultipleRecentCalls(call)"
                                                    type="button"
                                                    class="cd-stack-count-pill cd-num"
                                                    :class="{ 'is-open': isRecentLeadExpanded(call.lead_id) }"
                                                    :title="isRecentLeadExpanded(call.lead_id) ? t('Hide attempts') : t('Show all attempts')"
                                                    @click.stop="toggleRecentStack(call.lead_id)"
                                                >
                                                    <i class="fas fa-layer-group"></i>
                                                    <span>{{ call.calls.length }}×</span>
                                                </button>
                                                <span
                                                    v-else-if="!onlyMineRecent && !recentDays && call.lead_attempts_count > 1"
                                                    class="small text-muted cd-num"
                                                >
                                                    ({{ call.lead_attempts_count }}×)
                                                </span>
                                            </div>
                                        </td>
                                        <td class="small text-muted">
                                            <span v-if="call.note" class="d-block text-truncate" :title="call.note">
                                                {{ call.note }}
                                            </span>
                                            <span v-else class="opacity-50">—</span>
                                        </td>
                                        <td class="small text-truncate" :title="call.user_name || ''">
                                            {{ call.user_name || '—' }}
                                        </td>
                                        <td class="text-end">
                                            <button
                                                type="button"
                                                class="btn btn-sm cd-btn-details"
                                                @click.stop="openLeadDrawer(call.lead_id)"
                                                :title="t('Notes, callbacks & history')"
                                            >
                                                <i class="fas fa-info-circle"></i>
                                                <span>{{ t('Details') }}</span>
                                            </button>
                                        </td>
                                    </tr>

                                    <tr
                                        v-if="hasMultipleRecentCalls(call) && isRecentLeadExpanded(call.lead_id)"
                                        class="cd-stack-row"
                                    >
                                        <td colspan="7" class="p-0">
                                            <div class="cd-stack-tray">
                                                <div class="cd-stack-tray-header">
                                                    <span class="cd-stack-tray-title">
                                                        <i class="fas fa-history me-1 text-primary opacity-75"></i>
                                                        {{ t('All call attempts') }}
                                                        <span class="text-muted fw-normal cd-num">({{ call.calls.length }})</span>
                                                    </span>
                                                </div>
                                                <div class="cd-stack-list">
                                                    <div
                                                        v-for="(attempt, idx) in call.calls"
                                                        :key="attempt.id"
                                                        class="cd-stack-item"
                                                        :class="{ 'cd-stack-item--latest': idx === 0 }"
                                                    >
                                                        <span class="cd-stack-attempt cd-num">
                                                            #{{ attempt.attempt_number }}
                                                        </span>
                                                        <span class="cd-stack-time cd-num">
                                                            {{ formatDateTime(attempt.start_date) }}
                                                        </span>
                                                        <span class="cd-stack-outcome">
                                                            <span
                                                                v-if="attempt.outcome === 'success'"
                                                                class="badge badge-soft-success"
                                                            >
                                                                <i class="fas fa-check me-1"></i>{{ t('Reached') }}
                                                            </span>
                                                            <span
                                                                v-else-if="attempt.outcome === 'failed'"
                                                                class="badge badge-soft-warning"
                                                            >
                                                                <i class="fas fa-phone-slash me-1"></i>{{ t('Not reached') }}
                                                            </span>
                                                            <span v-else class="badge badge-soft-secondary">
                                                                {{ t('Call') }}
                                                            </span>
                                                        </span>
                                                        <span
                                                            class="cd-stack-note"
                                                            :class="{ 'opacity-50': !attempt.note }"
                                                            :title="attempt.note || ''"
                                                        >
                                                            {{ attempt.note || '—' }}
                                                        </span>
                                                        <span class="cd-stack-user text-truncate" :title="attempt.user_name || ''">
                                                            <i class="far fa-user me-1 opacity-75"></i>{{ attempt.user_name || '—' }}
                                                        </span>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>

            <!-- Pagination Footer -->
            <div
                v-if="currentMeta.total > 0"
                class="cd-pagination"
            >
                <div class="small text-muted cd-num">
                    {{ t('Showing') }} {{ currentMeta.from }}–{{ currentMeta.to }} {{ t('of') }} {{ currentMeta.total }}
                </div>

                <nav v-if="currentMeta.last_page > 1" aria-label="Pagination">
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item" :class="{ disabled: currentMeta.current_page <= 1 }">
                            <button class="page-link" @click="goToPage(currentMeta.current_page - 1)">
                                &laquo;
                            </button>
                        </li>
                        <li
                            v-for="page in visiblePages"
                            :key="page"
                            class="page-item"
                            :class="{ active: page === currentMeta.current_page }"
                        >
                            <button class="page-link cd-num" @click="goToPage(page)">{{ page }}</button>
                        </li>
                        <li class="page-item" :class="{ disabled: currentMeta.current_page >= currentMeta.last_page }">
                            <button class="page-link" @click="goToPage(currentMeta.current_page + 1)">
                                &raquo;
                            </button>
                        </li>
                    </ul>
                </nav>
            </div>
        </div>

        <!-- Lead Call Activity & Notes Slide-over Drawer -->
        <LeadCallDrawer
            v-model="drawerOpen"
            :lead-id="drawerLeadId"
            :can-manage-activities="canManageActivities"
            :routes="routes"
            :campaign-color-ids="campaignColorIds"
            @call-logged="handleDrawerUpdate"
            @activity-deleted="handleDrawerUpdate"
            @assignment-changed="handleDrawerUpdate"
            @lead-lost="handleLeadLost"
        />

        <!-- Interactive Spotlight Guided Tour -->
        <CallDashboardTour
            v-model="tourOpen"
            :steps="tourSteps"
            @completed="markTourSeen"
            @update:modelValue="(val) => { if (!val) markTourSeen(); }"
        />
    </div>
</template>

<style scoped>
.cd-welcome-banner {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    background: #ffffff;
    border: 1px solid #d4e2fa;
    border-radius: 10px;
    padding: 0.75rem 1rem;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
}

.cd-welcome-icon {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    background: rgba(63, 128, 234, 0.14);
    color: #3f80ea;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.cd-min-w-0 {
    min-width: 0;
    flex: 1 1 auto;
}

.cd-num {
    font-variant-numeric: tabular-nums;
}

/* KPI Cards */
.cd-kpi-card {
    border: 1px solid transparent;
    transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.cd-kpi-card:hover {
    transform: translateY(-1px);
    box-shadow: 0 0.25rem 0.75rem rgba(16, 24, 40, 0.07);
}

.cd-kpi-card--active {
    border-color: #3f80ea;
    box-shadow: 0 0.15rem 0.5rem rgba(63, 128, 234, 0.12);
}

.cd-kpi-value {
    font-size: 1.55rem;
    font-weight: 600;
    line-height: 1.15;
    color: #293042;
    font-variant-numeric: tabular-nums;
    margin-bottom: 0.2rem;
}

.cd-kpi-label {
    font-size: 0.825rem;
    color: #5c6773;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.cd-kpi-meta {
    margin-top: 0.6rem;
    font-size: 0.75rem;
    color: #6c757d;
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
    font-variant-numeric: tabular-nums;
}

.cd-dot {
    opacity: 0.5;
}

.cd-kpi-icon {
    width: 38px;
    height: 38px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 0.95rem;
}

.cd-kpi-icon--primary {
    background: rgba(63, 128, 234, 0.14);
    color: #3f80ea;
}

.cd-kpi-icon--info {
    background: rgba(31, 155, 207, 0.14);
    color: #1f9bcf;
}

.cd-kpi-icon--success {
    background: rgba(75, 191, 115, 0.15);
    color: #2f8f53;
}

.cd-kpi-icon--warning {
    background: rgba(229, 165, 75, 0.18);
    color: #9c5b00;
}

/* Shared Card Header */
.cd-card-header {
    padding: 0.875rem 1.25rem;
    background: #ffffff;
    border-bottom: 1px solid #eef2f6;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    min-height: 56px;
}

/* Campaign Overview Table */
.cd-campaign-scroll {
    max-height: 248px;
    overflow-y: auto;
}

.cd-campaign-table {
    table-layout: fixed;
    width: 100%;
}

.cd-campaign-table thead th {
    position: sticky;
    top: 0;
    z-index: 2;
    background: #f8fafc;
    font-size: 0.73rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #5c6773;
    border-bottom: 1px solid #e6ecf2;
    padding: 0.6rem 0.65rem;
}

.cd-campaign-table tbody td {
    padding: 0.65rem 0.65rem;
}

.cd-campaign-table th:first-child,
.cd-campaign-table td:first-child {
    padding-left: 1.25rem;
}

.cd-campaign-table th:last-child,
.cd-campaign-table td:last-child {
    padding-right: 1.25rem;
}

.cd-camp-selected {
    background-color: rgba(63, 128, 234, 0.08) !important;
}

.cd-stage-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex-shrink: 0;
    display: inline-block;
}

.cd-camp-swatch {
    width: 9px;
    height: 9px;
    border-radius: 3px;
    flex-shrink: 0;
    display: inline-block;
}

/* Dedicated Underline Tabs */
.cd-tabs {
    display: flex;
    align-items: stretch;
    gap: 0.25rem;
    padding: 0 1.25rem;
    background: #ffffff;
    border-bottom: 1px solid #dee6ed;
    overflow-x: auto;
    scrollbar-width: none;
}

.cd-tabs::-webkit-scrollbar {
    display: none;
}

.cd-tab {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.65rem 0.9rem;
    border: 0;
    border-bottom: 2px solid transparent;
    margin-bottom: -1px;
    background: transparent;
    color: #5c6773;
    font-size: 0.84rem;
    font-weight: 500;
    white-space: nowrap;
    cursor: pointer;
    transition: color 0.15s ease, border-color 0.15s ease;
}

.cd-tab:hover:not(.cd-tab--active) {
    color: #293042;
}

.cd-tab--active {
    color: #3f80ea;
    border-bottom-color: #3f80ea;
    font-weight: 600;
}

.cd-tab-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    height: 20px;
    padding: 0 6px;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    background: #eef2f7;
    color: #495057;
}

.cd-tab-count--primary {
    background: rgba(63, 128, 234, 0.14);
    color: #245ec0;
}

.cd-tab-count--success {
    background: rgba(75, 191, 115, 0.18);
    color: #1f6b3d;
}

.cd-tab-count--danger {
    background: #d9534f;
    color: #ffffff;
}

/* Filter Toolbar */
.cd-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.625rem;
    padding: 0.75rem 1.25rem;
    background: #f8fafc;
    border-bottom: 1px solid #eef2f6;
}

.cd-toolbar-search {
    flex: 1 1 240px;
    min-width: 190px;
    max-width: 360px;
}

.cd-toolbar-select {
    flex: 0 1 215px;
    min-width: 165px;
}

.cd-toolbar-count {
    margin-left: auto;
    font-size: 0.8rem;
    color: #5c6773;
    white-space: nowrap;
}

/* Queue & Recent Calls Tables */
.cd-table {
    width: 100%;
    margin-bottom: 0;
}

.cd-table thead th {
    background: #f8fafc;
    font-size: 0.73rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #5c6773;
    border-bottom: 1px solid #e6ecf2;
    padding-top: 0.65rem;
    padding-bottom: 0.65rem;
    white-space: nowrap;
}

.cd-table tbody td {
    padding-top: 0.7rem;
    padding-bottom: 0.7rem;
}

.cd-table thead th:first-child,
.cd-table tbody tr:not(.cd-stack-row) > td:first-child {
    padding-left: 1.25rem;
}

.cd-table thead th:last-child,
.cd-table tbody tr:not(.cd-stack-row) > td:last-child {
    padding-right: 1.25rem;
}

@media (min-width: 992px) {
    .cd-table {
        table-layout: fixed;
    }

    .cd-col-contact { width: 18%; }
    .cd-col-phone { width: 14%; }
    .cd-col-campaign { width: 13%; }
    .cd-col-status { width: 14%; }
    .cd-col-assigned { width: 13%; }
    .cd-col-actions { width: 28%; }
}

@media (max-width: 991.98px) {
    .cd-table--queue {
        min-width: 1040px;
    }

    .cd-table--recent {
        min-width: 860px;
    }
}

.cd-campaign-pill {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    vertical-align: middle;
    border: 1px solid transparent;
    font-weight: 500;
}

.cd-row-reached {
    --bs-table-bg: rgba(75, 191, 115, 0.05);
}

.cd-row-assigned-other {
    --bs-table-bg: rgba(248, 250, 252, 0.85);
}

.cd-row-assigned-other > td:first-child {
    box-shadow: inset 3px 0 0 #cbd5e1;
}

.cd-row-called-today > td {
    opacity: 0.78;
}

/* Assigned Column Controls */
.cd-assigned-cell {
    display: flex;
    align-items: center;
    min-width: 0;
}

.cd-assign-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.24rem 0.58rem;
    border-radius: 999px;
    border: 1px dashed #b9c9de;
    background: #ffffff;
    color: #3b5998;
    font-size: 0.75rem;
    font-weight: 500;
    line-height: 1.25;
    white-space: nowrap;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-assign-btn:hover:not(:disabled) {
    background: #eef4ff;
    border-style: solid;
    border-color: #3f80ea;
    color: #245ec0;
}

.cd-assign-btn:disabled {
    opacity: 0.65;
    cursor: default;
}

.cd-assignee-stack {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.2rem;
    min-width: 0;
    max-width: 100%;
}

.cd-assignee-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    max-width: 100%;
    padding: 0.18rem 0.45rem 0.18rem 0.22rem;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 500;
    line-height: 1.25;
}

.cd-assignee-pill--me {
    background: rgba(63, 128, 234, 0.12);
    border: 1px solid rgba(63, 128, 234, 0.28);
    color: #1f53b5;
}

.cd-assignee-pill--other {
    background: #f1f5f9;
    border: 1px solid #dbe3ec;
    color: #475569;
}

.cd-assignee-avatar {
    width: 18px;
    height: 18px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.62rem;
    font-weight: 700;
    flex-shrink: 0;
}

.cd-assignee-avatar--me {
    background: #3f80ea;
    color: #ffffff;
}

.cd-assignee-avatar--other {
    background: #cbd5e1;
    color: #334155;
}

.cd-assignee-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cd-unassign-btn {
    border: 0;
    background: transparent;
    color: #5b7bb6;
    width: 16px;
    height: 16px;
    padding: 0;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.65rem;
    cursor: pointer;
    flex-shrink: 0;
    transition: background-color 0.15s ease, color 0.15s ease;
}

.cd-unassign-btn:hover:not(:disabled) {
    background: rgba(63, 128, 234, 0.18);
    color: #1e40af;
}

.cd-takeover-trigger {
    border: 0;
    background: transparent;
    padding: 0 0.2rem;
    color: #64748b;
    font-size: 0.71rem;
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    cursor: pointer;
    transition: color 0.15s ease;
}

.cd-takeover-trigger:hover:not(:disabled) {
    color: #245ec0;
    text-decoration: underline;
}

.cd-takeover-confirm {
    display: inline-flex;
    align-items: center;
    gap: 0.28rem;
    flex-wrap: wrap;
}

.cd-takeover-yes {
    border: 1px solid #3f80ea;
    background: #3f80ea;
    color: #ffffff;
    border-radius: 4px;
    padding: 0.05rem 0.38rem;
    font-size: 0.69rem;
    font-weight: 600;
    line-height: 1.3;
    cursor: pointer;
}

.cd-takeover-yes:hover:not(:disabled) {
    background: #2f6fd8;
}

.cd-takeover-cancel {
    border: 1px solid #d5dce3;
    background: #ffffff;
    color: #475569;
    border-radius: 4px;
    padding: 0.05rem 0.35rem;
    font-size: 0.69rem;
    line-height: 1.3;
    cursor: pointer;
}

.cd-takeover-cancel:hover {
    background: #f1f5f9;
}

/* Action Controls */
.cd-actions {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.35rem;
    white-space: nowrap;
}

.cd-btn-retry {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    background: #fff8eb;
    border: 1px solid #e5a54b;
    color: #8a4f00;
    font-weight: 500;
    padding: 0.28rem 0.55rem;
}

.cd-btn-retry:hover:not(:disabled) {
    background: #fdecc8;
    border-color: #d4922f;
    color: #6b3d00;
}

.cd-btn-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 999px;
    background: #e5a54b;
    color: #ffffff;
    font-size: 0.7rem;
    font-weight: 600;
    line-height: 1;
}

.cd-btn-reached {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.28rem 0.55rem;
}

.cd-btn-reached-soft {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.28rem 0.55rem;
    background: #edf9f1;
    border: 1px solid #4bbf73;
    color: #1f6b3d;
}

.cd-btn-reached-soft:hover:not(:disabled) {
    background: #d7f3e0;
    border-color: #3da762;
    color: #16502d;
}

.cd-btn-details {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.28rem 0.55rem;
    color: #495057;
    background: #ffffff;
    border: 1px solid #d5dce3;
}

.cd-btn-details:hover {
    background: #f1f5f9;
    border-color: #bfc9d4;
    color: #293042;
}

/* Segmented Controls & Subtle Neutral Buttons */
.cd-segmented {
    display: inline-flex;
    align-items: center;
    background: #f1f5f9;
    padding: 3px;
    border-radius: 8px;
    gap: 2px;
}

.cd-segmented-btn {
    border: 0;
    border-radius: 6px;
    padding: 0.25rem 0.55rem;
    font-size: 0.76rem;
    font-weight: 500;
    color: #64748b;
    background: transparent;
    line-height: 1.3;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
    white-space: nowrap;
}

.cd-segmented-btn:hover:not(.cd-segmented-btn--active) {
    color: #1e293b;
}

.cd-segmented-btn--active {
    background: #ffffff;
    color: #1e293b;
    font-weight: 600;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.08);
}

.cd-subtle-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.28rem 0.6rem;
    border-radius: 7px;
    border: 1px solid #dbe3ec;
    background: #ffffff;
    color: #475569;
    font-size: 0.78rem;
    font-weight: 500;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-subtle-btn:hover {
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #1e293b;
}

.cd-icon-btn {
    width: 30px;
    height: 30px;
    padding: 0;
    border-radius: 7px;
    border: 1px solid #dbe3ec;
    background: #ffffff;
    color: #475569;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-icon-btn:hover:not(:disabled) {
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #1e293b;
}

.cd-icon-btn:disabled {
    opacity: 0.6;
    cursor: default;
}

/* Loading Skeleton */
.cd-skeleton {
    display: block;
    height: 14px;
    border-radius: 4px;
    background: linear-gradient(90deg, #eef2f6 25%, #f7f9fc 50%, #eef2f6 75%);
    background-size: 200% 100%;
    animation: cd-shimmer 1.2s ease-in-out infinite;
}

@keyframes cd-shimmer {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}

/* Pagination Footer */
.cd-pagination {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding: 0.75rem 1.25rem;
    border-top: 1px solid #eef2f6;
}

/* Stacked Recent Calls */
.cd-row-expandable {
    cursor: pointer;
}

.cd-row-expanded > td {
    background-color: #f8fafd;
    border-bottom-color: #e6ecf2;
}

.cd-stack-toggle {
    width: 22px;
    height: 22px;
    padding: 0;
    border: 1px solid #dbe3ec;
    border-radius: 6px;
    background: #ffffff;
    color: #475569;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.65rem;
    flex-shrink: 0;
    cursor: pointer;
    transition: transform 0.15s ease, background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-stack-toggle:hover {
    background: #eef4ff;
    border-color: #bfdbfe;
    color: #2563eb;
}

.cd-stack-toggle.is-open {
    background: #eef4ff;
    border-color: #93c5fd;
    color: #2563eb;
}

.cd-stack-toggle.is-open i {
    transform: rotate(90deg);
}

.cd-stack-toggle i {
    transition: transform 0.15s ease;
}

.cd-stack-spacer {
    display: inline-block;
    width: 22px;
    flex-shrink: 0;
}

.cd-stack-count-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    padding: 0.15rem 0.48rem;
    border-radius: 999px;
    border: 1px solid #cbd5e1;
    background: #f8fafc;
    color: #334155;
    font-size: 0.72rem;
    font-weight: 600;
    line-height: 1.2;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-stack-count-pill:hover,
.cd-stack-count-pill.is-open {
    background: #eef4ff;
    border-color: #93c5fd;
    color: #1d4ed8;
}

.cd-stack-row > td {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
}

.cd-stack-row:hover > td {
    --bs-table-hover-bg: #f8fafc;
    background: #f8fafc;
}

.cd-stack-tray {
    padding: 0.65rem 1.25rem 0.8rem 3.125rem;
    border-left: 3px solid #93c5fd;
    background: linear-gradient(180deg, #f5f8fc 0%, #f9fbfd 100%);
}

.cd-stack-tray-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.45rem;
}

.cd-stack-tray-title {
    font-size: 0.72rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #475569;
}

.cd-stack-list {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.cd-stack-item {
    display: grid;
    grid-template-columns: 44px 135px 130px minmax(140px, 1fr) 150px;
    align-items: center;
    gap: 0.65rem;
    padding: 0.42rem 0.7rem;
    border-radius: 7px;
    background: #ffffff;
    border: 1px solid #e6ecf2;
    font-size: 0.8rem;
}

.cd-stack-item--latest {
    border-color: #cbdcf5;
}

.cd-stack-attempt {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 0.12rem 0.35rem;
    border-radius: 5px;
    background: #f1f5f9;
    color: #334155;
    font-size: 0.73rem;
    font-weight: 600;
}

.cd-stack-time {
    color: #475569;
    white-space: nowrap;
}

.cd-stack-note {
    color: #475569;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cd-stack-user {
    color: #475569;
    text-align: right;
}

@media (max-width: 991.98px) {
    .cd-stack-tray {
        padding-left: 1rem;
        padding-right: 1rem;
    }

    .cd-stack-item {
        grid-template-columns: 42px 125px 120px 1fr;
    }

    .cd-stack-user {
        grid-column: 2 / -1;
        text-align: left;
    }
}
</style>
