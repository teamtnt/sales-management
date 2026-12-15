<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { useI18n } from 'vue-i18n';
import { getCampaignPillStyle } from './campaignColors';

const { t, locale } = useI18n();

const props = defineProps({
    modelValue: {
        type: Boolean,
        default: false,
    },
    leadId: {
        type: Number,
        default: null,
    },
    canManageActivities: {
        type: Boolean,
        default: true,
    },
    routes: {
        type: Object,
        required: true,
    },
    campaignColorIds: {
        type: Array,
        default: () => [],
    },
});

const emit = defineEmits(['update:modelValue', 'call-logged', 'activity-deleted', 'assignment-changed', 'lead-lost']);

const drawerRef = ref(null);
let bsOffcanvas = null;

const loading = ref(false);
const submittingCall = ref(false);
const submittingNote = ref(false);
const submittingLost = ref(false);
const submittingAssign = ref(false);
const confirmTakeover = ref(false);
const copiedPhone = ref(false);
const details = ref(null);
let copyPhoneTimer = null;

const outcome = ref('failed');
const callNote = ref('');
const scheduleCallback = ref(false);
const activeCallbackPreset = ref(null); // 1 | 3 | 7 | 'custom' | null
const callbackDate = ref('');
const callbackNote = ref('');
const completeOpenCallbacks = ref(false);

const newNoteText = ref('');
const showLostConfirm = ref(false);
const lostReason = ref('');

const lead = computed(() => details.value?.lead || null);
const lostStage = computed(() => details.value?.lost_stage || null);
const contact = computed(() => lead.value?.contact || null);
const contactDetails = computed(() => details.value?.contact_details || null);
const activities = computed(() => details.value?.activities || []);
const notes = computed(() => details.value?.notes || []);

const displayTitle = computed(() => {
    return contact.value?.fullname || contact.value?.company_name || t('Lead Details');
});

const showCompanySubtitle = computed(() => {
    const company = (contact.value?.company_name || '').trim();
    const title = (displayTitle.value || '').trim();
    return company !== '' && company.toLowerCase() !== title.toLowerCase();
});

const contactInitials = computed(() => {
    const parts = (displayTitle.value || '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return 'L';
    const first = parts[0].charAt(0);
    const last = parts.length > 1 ? parts[parts.length - 1].charAt(0) : '';
    return (first + last).toUpperCase();
});

const dateLocale = computed(() => (locale.value === 'de' ? 'de-DE' : 'en-GB'));

const preferredContactLabel = computed(() => {
    const method = lead.value?.preferred_contact_method;
    if (!method) return null;
    return {
        email: t('Email'),
        phone: t('Phone'),
        email_and_phone: t('Email or Phone'),
    }[method] || null;
});

const formatDateTime = (val) => {
    if (!val) return '';
    const date = typeof val === 'number' ? new Date(val * 1000) : new Date(val);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(dateLocale.value, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
};

const setQuickCallback = (daysAhead) => {
    if (activeCallbackPreset.value === daysAhead && scheduleCallback.value) {
        activeCallbackPreset.value = null;
        scheduleCallback.value = false;
        callbackDate.value = '';
        return;
    }

    const target = new Date();
    target.setDate(target.getDate() + daysAhead);
    target.setHours(9, 0, 0, 0);

    const pad = (n) => String(n).padStart(2, '0');
    callbackDate.value = `${target.getFullYear()}-${pad(target.getMonth() + 1)}-${pad(target.getDate())}T${pad(target.getHours())}:${pad(target.getMinutes())}`;
    activeCallbackPreset.value = daysAhead;
    scheduleCallback.value = true;
};

const toggleCustomCallback = () => {
    if (activeCallbackPreset.value === 'custom' && scheduleCallback.value) {
        activeCallbackPreset.value = null;
        scheduleCallback.value = false;
        callbackDate.value = '';
        return;
    }
    activeCallbackPreset.value = 'custom';
    scheduleCallback.value = true;
};

const resetForms = () => {
    outcome.value = 'failed';
    callNote.value = '';
    scheduleCallback.value = false;
    activeCallbackPreset.value = null;
    callbackDate.value = '';
    callbackNote.value = '';
    completeOpenCallbacks.value = false;
    newNoteText.value = '';
    showLostConfirm.value = false;
    lostReason.value = '';
    confirmTakeover.value = false;
    copiedPhone.value = false;
};

const copyPhone = async () => {
    const phone = contact.value?.phone;
    if (!phone) return;
    try {
        await navigator.clipboard?.writeText(phone);
        copiedPhone.value = true;
        clearTimeout(copyPhoneTimer);
        copyPhoneTimer = setTimeout(() => {
            copiedPhone.value = false;
        }, 1500);
    } catch {
        // Ignore clipboard errors in restricted contexts
    }
};

const fetchDetails = async () => {
    if (!props.leadId) return;
    loading.value = true;
    try {
        const url = props.routes.leadDetails.replace(':leadId', props.leadId);
        const { data } = await axios.get(url);
        details.value = data;
    } catch (error) {
        console.error('Error loading lead details:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not load lead details.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } finally {
        loading.value = false;
    }
};

const handleAssign = async (action = 'assign') => {
    if (!props.leadId || submittingAssign.value) return;
    submittingAssign.value = true;
    confirmTakeover.value = false;

    try {
        const url = props.routes.assignLead.replace(':leadId', props.leadId);
        const { data } = await axios.post(url, { action });
        if (data.lead && details.value) {
            details.value.lead = data.lead;
        }
        emit('assignment-changed', data.lead);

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
            if (details.value) {
                details.value.lead = error.response.data.lead;
            }
            emit('assignment-changed', error.response.data.lead);
            const ownerName = error.response.data.assigned_to_name || t('A colleague');
            window.notyf?.open({
                type: 'warning',
                message: `${ownerName} ${t('already took this lead.')}`,
                duration: 2800,
                position: { x: 'right', y: 'bottom' },
                dismissible: true,
            });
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
        submittingAssign.value = false;
    }
};

const submitCall = async () => {
    if (!props.leadId || submittingCall.value) return;
    submittingCall.value = true;

    try {
        const url = props.routes.logCall.replace(':leadId', props.leadId);
        const payload = {
            outcome: outcome.value,
            note: callNote.value,
            complete_open_callbacks: completeOpenCallbacks.value,
        };

        if (scheduleCallback.value && callbackDate.value) {
            const parsedCb = new Date(callbackDate.value);
            payload.callback_date = Number.isNaN(parsedCb.getTime())
                ? callbackDate.value
                : parsedCb.toISOString();
            payload.callback_note = callbackNote.value || 'Wiedervorlage';
        }

        const { data } = await axios.post(url, payload);

        callNote.value = '';
        scheduleCallback.value = false;
        activeCallbackPreset.value = null;
        callbackDate.value = '';
        callbackNote.value = '';

        await fetchDetails();
        emit('call-logged', data.lead);

        window.notyf?.open({
            type: 'success',
            message: outcome.value === 'success' ? t('Call marked as reached!') : t('Call attempt logged!'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error saving call:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not save call activity.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } finally {
        submittingCall.value = false;
    }
};

const submitNote = async () => {
    if (!props.leadId || !newNoteText.value.trim() || submittingNote.value) return;
    submittingNote.value = true;

    try {
        const url = props.routes.storeNote.replace(':leadId', props.leadId);
        const { data } = await axios.post(url, { note: newNoteText.value.trim() });
        if (data.note && details.value) {
            details.value.notes = [data.note, ...(details.value.notes || [])];
        }
        newNoteText.value = '';
        window.notyf?.open({
            type: 'success',
            message: t('Note saved!'),
            duration: 2000,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error saving note:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not save note.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } finally {
        submittingNote.value = false;
    }
};

const deleteActivity = async (activityId) => {
    if (!props.leadId || !confirm(t('Delete this activity?'))) return;

    try {
        const url = props.routes.destroyActivity
            .replace(':leadId', props.leadId)
            .replace(':activityId', activityId);
        const { data } = await axios.delete(url);
        await fetchDetails();
        emit('activity-deleted', data.lead);

        window.notyf?.open({
            type: 'success',
            message: t('Activity deleted!'),
            duration: 2000,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error deleting activity:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not delete activity.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    }
};

const deleteNote = async (noteId) => {
    if (!props.leadId || !confirm(t('Delete this note?'))) return;

    try {
        const url = props.routes.destroyNote
            .replace(':leadId', props.leadId)
            .replace(':noteId', noteId);
        await axios.delete(url);

        if (details.value?.notes) {
            details.value.notes = details.value.notes.filter((n) => n.id !== noteId);
        }

        window.notyf?.open({
            type: 'success',
            message: t('Note deleted!'),
            duration: 2000,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error deleting note:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not delete note.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    }
};

const timelineDotClass = (act) => {
    if (!act.is_done) return 'cd-tl-dot--info';
    if (act.outcome === 'success') return 'cd-tl-dot--success';
    if (act.outcome === 'failed') return 'cd-tl-dot--warning';
    return 'cd-tl-dot--neutral';
};

const confirmMarkLost = async () => {
    if (!props.leadId || submittingLost.value) return;
    submittingLost.value = true;

    try {
        const url = props.routes.markLost.replace(':leadId', props.leadId);
        const { data } = await axios.post(url, {
            reason: lostReason.value.trim() || null,
        });

        showLostConfirm.value = false;
        lostReason.value = '';

        emit('lead-lost', data.lead_id);
        closeDrawer();

        window.notyf?.open({
            type: 'success',
            message: t('Contact moved to Lost!'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } catch (error) {
        console.error('Error marking lead as lost:', error);
        window.notyf?.open({
            type: 'danger',
            message: t('Could not mark contact as lost.'),
            duration: 2500,
            position: { x: 'right', y: 'bottom' },
            dismissible: true,
        });
    } finally {
        submittingLost.value = false;
    }
};

const closeDrawer = () => {
    bsOffcanvas?.hide();
};

const handleHidden = () => {
    emit('update:modelValue', false);
};

onMounted(() => {
    if (drawerRef.value && window.bootstrap?.Offcanvas) {
        bsOffcanvas = window.bootstrap.Offcanvas.getOrCreateInstance(drawerRef.value);
        drawerRef.value.addEventListener('hidden.bs.offcanvas', handleHidden);
        if (props.modelValue && props.leadId) {
            resetForms();
            fetchDetails();
            bsOffcanvas.show();
        }
    }
});

onBeforeUnmount(() => {
    clearTimeout(copyPhoneTimer);
    if (drawerRef.value) {
        drawerRef.value.removeEventListener('hidden.bs.offcanvas', handleHidden);
    }
    bsOffcanvas?.dispose();
    bsOffcanvas = null;
});

watch(
    () => [props.modelValue, props.leadId],
    ([open, newLeadId], [, oldLeadId]) => {
        if (!bsOffcanvas && drawerRef.value && window.bootstrap?.Offcanvas) {
            bsOffcanvas = window.bootstrap.Offcanvas.getOrCreateInstance(drawerRef.value);
        }

        if (open && newLeadId) {
            if (newLeadId !== oldLeadId || !details.value) {
                resetForms();
                fetchDetails();
            }
            bsOffcanvas?.show();
        } else if (!open) {
            bsOffcanvas?.hide();
        }
    }
);
</script>

<template>
    <div
        ref="drawerRef"
        class="offcanvas offcanvas-end cd-drawer"
        tabindex="-1"
        id="leadCallDrawer"
        aria-labelledby="leadCallDrawerLabel"
    >
        <!-- Clean Header -->
        <div class="offcanvas-header cd-drawer-header">
            <div class="d-flex align-items-start gap-2 cd-drawer-title-wrap">
                <div class="cd-lead-avatar" aria-hidden="true">{{ contactInitials }}</div>
                <div class="cd-drawer-title-wrap">
                    <h5 class="offcanvas-title cd-drawer-title text-truncate" id="leadCallDrawerLabel" :title="displayTitle">
                        {{ displayTitle }}
                    </h5>
                    <div v-if="lead" class="d-flex flex-wrap align-items-center gap-1 mt-1">
                        <span v-if="showCompanySubtitle" class="small text-muted text-truncate me-1">
                            {{ contact.company_name }}
                        </span>
                        <span
                            v-if="lead.campaign"
                            class="badge fw-medium"
                            :style="getCampaignPillStyle(lead.campaign.id, props.campaignColorIds)"
                        >
                            {{ lead.campaign.name }}
                        </span>
                        <span v-if="lead.stage" class="cd-stage-pill">
                            <span
                                class="cd-stage-dot"
                                :style="{ backgroundColor: lead.stage.color || '#3F80EA' }"
                            ></span>
                            {{ lead.stage.name }}
                        </span>
                    </div>
                </div>
            </div>
            <button type="button" class="btn-close flex-shrink-0 mt-1" @click="closeDrawer" aria-label="Close"></button>
        </div>

        <!-- Calm Light Canvas Body -->
        <div class="offcanvas-body cd-drawer-body">
            <!-- Loading Skeleton -->
            <div v-if="loading && !details" class="d-flex flex-column gap-3">
                <div class="cd-drawer-skeleton" style="height: 140px;"></div>
                <div class="cd-drawer-skeleton" style="height: 220px;"></div>
                <div class="cd-drawer-skeleton" style="height: 150px;"></div>
            </div>

            <template v-else-if="lead">
                <div v-if="lead.is_unsubscribed" class="alert alert-danger py-2 px-3 small mb-3 rounded-3">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    {{ t('Contact is marked as Unsubscribed.') }}
                </div>

                <!-- 1. Contact Card -->
                <div class="cd-section-card mb-3">
                    <div v-if="contact?.phone" class="mb-3">
                        <div class="cd-phone-display">
                            <span class="cd-phone-display-left">
                                <span class="cd-phone-display-icon" aria-hidden="true">
                                    <i class="fas fa-phone-alt"></i>
                                </span>
                                <span class="cd-phone-display-number cd-num">{{ contact.phone }}</span>
                            </span>
                            <button
                                type="button"
                                class="cd-copy-phone-btn"
                                @click="copyPhone"
                                :title="copiedPhone ? t('Copied') : t('Copy phone number')"
                                :aria-label="copiedPhone ? t('Copied') : t('Copy phone number')"
                            >
                                <i :class="copiedPhone ? 'fas fa-check text-success' : 'far fa-copy'"></i>
                            </button>
                        </div>
                    </div>
                    <div v-else class="text-danger small mb-3">
                        <i class="fas fa-phone-slash me-1"></i>{{ t('No phone number stored') }}
                    </div>

                    <!-- Lead Assignment Bar -->
                    <div class="cd-drawer-assign-bar mb-3">
                        <div class="d-flex align-items-center gap-2 min-w-0">
                            <template v-if="lead.assigned_to">
                                <span
                                    class="cd-drawer-assign-avatar"
                                    :class="lead.assigned_to.is_me ? 'is-me' : 'is-other'"
                                    aria-hidden="true"
                                >
                                    {{ lead.assigned_to.initials }}
                                </span>
                                <span class="small text-truncate">
                                    <template v-if="lead.assigned_to.is_me">
                                        <strong class="text-primary">{{ t('Assigned to you') }}</strong>
                                    </template>
                                    <template v-else>
                                        <span class="text-muted">{{ t('Assigned to') }}</span>
                                        <strong class="ms-1 text-body">{{ lead.assigned_to.name }}</strong>
                                    </template>
                                </span>
                            </template>
                            <template v-else>
                                <span class="cd-drawer-assign-avatar is-empty" aria-hidden="true">
                                    <i class="fas fa-user"></i>
                                </span>
                                <span class="small text-muted">{{ t('Unassigned') }}</span>
                            </template>
                        </div>

                        <div v-if="canManageActivities" class="d-flex align-items-center gap-1 flex-shrink-0">
                            <button
                                v-if="!lead.assigned_to"
                                type="button"
                                class="cd-btn-subtle cd-btn-subtle--primary"
                                :disabled="submittingAssign"
                                @click="handleAssign('assign')"
                            >
                                <span v-if="submittingAssign" class="spinner-border spinner-border-sm"></span>
                                <i v-else class="fas fa-user-plus"></i>
                                <span>{{ t('Assign to me') }}</span>
                            </button>

                            <button
                                v-else-if="lead.assigned_to.is_me"
                                type="button"
                                class="cd-btn-subtle"
                                :disabled="submittingAssign"
                                @click="handleAssign('unassign')"
                            >
                                <span v-if="submittingAssign" class="spinner-border spinner-border-sm"></span>
                                <i v-else class="fas fa-times"></i>
                                <span>{{ t('Unassign') }}</span>
                            </button>

                            <template v-else>
                                <div v-if="confirmTakeover" class="d-inline-flex align-items-center gap-1">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-primary py-0 px-2"
                                        style="font-size: 0.74rem; line-height: 1.5;"
                                        :disabled="submittingAssign"
                                        @click="handleAssign('takeover')"
                                    >
                                        {{ t('Yes') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="cd-btn-subtle py-0 px-2"
                                        style="font-size: 0.74rem; line-height: 1.5;"
                                        @click="confirmTakeover = false"
                                    >
                                        {{ t('Cancel') }}
                                    </button>
                                </div>
                                <button
                                    v-else
                                    type="button"
                                    class="cd-btn-subtle"
                                    :disabled="submittingAssign"
                                    @click="confirmTakeover = true"
                                >
                                    <i class="fas fa-exchange-alt"></i>
                                    <span>{{ t('Take over') }}</span>
                                </button>
                            </template>
                        </div>
                    </div>

                    <div class="d-flex flex-column gap-2">
                        <div v-if="contact?.email" class="cd-info-row text-truncate">
                            <i class="fas fa-envelope cd-info-icon"></i>
                            <a :href="`mailto:${contact.email}`" class="text-decoration-none">{{ contact.email }}</a>
                        </div>

                        <div v-if="contactDetails?.city || contactDetails?.address" class="cd-info-row">
                            <i class="fas fa-map-marker-alt cd-info-icon"></i>
                            <span>{{ [contactDetails.address, contactDetails.postal, contactDetails.city, contactDetails.country].filter(Boolean).join(', ') }}</span>
                        </div>

                        <div v-if="preferredContactLabel" class="cd-preferred-box mt-1">
                            <i class="fas fa-star me-1"></i>
                            <span class="fw-semibold">{{ t('Preferred') }}: {{ preferredContactLabel }}</span>
                            <span v-if="lead.preferred_contact_time" class="ms-2 opacity-75">
                                · {{ t('Available') }}: {{ lead.preferred_contact_time }}
                            </span>
                        </div>

                        <div v-if="lead.tags && lead.tags.length" class="d-flex flex-wrap gap-1 mt-1">
                            <span
                                v-for="tag in lead.tags"
                                :key="tag.name"
                                class="cd-tag-pill"
                                :class="tag.is_unsubscribed ? 'cd-tag-pill--danger' : ''"
                            >
                                {{ tag.name }}
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="contact?.edit_url || contact?.offer_url"
                        class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top"
                    >
                        <a
                            v-if="contact?.edit_url"
                            :href="contact.edit_url"
                            target="_blank"
                            class="cd-btn-subtle"
                        >
                            <i class="fas fa-external-link-alt"></i>
                            <span>{{ t('Edit contact') }}</span>
                        </a>
                        <a
                            v-if="contact?.offer_url"
                            :href="contact.offer_url"
                            target="_blank"
                            class="cd-btn-subtle cd-btn-subtle--primary"
                        >
                            <i class="fas fa-plus"></i>
                            <span>Neues Angebot</span>
                        </a>
                    </div>
                </div>

                <!-- 2. Log Call Attempt Card -->
                <div v-if="canManageActivities" class="cd-section-card mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="cd-section-title">
                            <i class="fas fa-headset text-primary me-2"></i>{{ t('Log Call Attempt') }}
                        </div>
                        <span class="badge cd-num" :class="lead.is_reached ? 'badge-soft-success' : 'badge-soft-secondary'">
                            {{ lead.attempts_count }} {{ lead.attempts_count === 1 ? t('Attempt') : t('Attempts') }}
                        </span>
                    </div>

                    <form @submit.prevent="submitCall">
                        <!-- Segmented Outcome Switch -->
                        <div class="cd-outcome-track mb-3" role="group" :aria-label="t('Outcome')">
                            <button
                                type="button"
                                class="cd-outcome-option"
                                :class="{ 'cd-outcome-option--failed': outcome === 'failed' }"
                                @click="outcome = 'failed'"
                            >
                                <i class="fas fa-phone-slash"></i>
                                <span>{{ t('Not reached') }}</span>
                            </button>
                            <button
                                type="button"
                                class="cd-outcome-option"
                                :class="{ 'cd-outcome-option--success': outcome === 'success' }"
                                @click="outcome = 'success'"
                            >
                                <i class="fas fa-check"></i>
                                <span>{{ t('Reached') }}</span>
                            </button>
                        </div>

                        <div class="mb-2">
                            <textarea
                                v-model="callNote"
                                rows="2"
                                class="form-control form-control-sm cd-input"
                                :placeholder="t('Optional call note (e.g. mailbox, busy, spoke with...)')"
                            ></textarea>
                        </div>

                        <div v-if="lead.next_callback" class="form-check mb-2 small">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                id="drawer-complete-callbacks"
                                v-model="completeOpenCallbacks"
                            >
                            <label class="form-check-label text-muted" for="drawer-complete-callbacks">
                                {{ t('Mark existing callback as completed') }}
                            </label>
                        </div>

                        <!-- Quick Wiedervorlage Pills -->
                        <div class="mb-3">
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                <span class="small text-muted me-1">
                                    <i class="fas fa-clock me-1"></i>{{ t('Callback') }}:
                                </span>
                                <button
                                    type="button"
                                    class="cd-pill-chip"
                                    :class="{ 'cd-pill-chip--active': activeCallbackPreset === 1 }"
                                    @click="setQuickCallback(1)"
                                >
                                    {{ t('Tomorrow') }}
                                </button>
                                <button
                                    type="button"
                                    class="cd-pill-chip"
                                    :class="{ 'cd-pill-chip--active': activeCallbackPreset === 3 }"
                                    @click="setQuickCallback(3)"
                                >
                                    +3 {{ t('Days') }}
                                </button>
                                <button
                                    type="button"
                                    class="cd-pill-chip"
                                    :class="{ 'cd-pill-chip--active': activeCallbackPreset === 7 }"
                                    @click="setQuickCallback(7)"
                                >
                                    +1 {{ t('Week') }}
                                </button>
                                <button
                                    type="button"
                                    class="cd-pill-chip"
                                    :class="{ 'cd-pill-chip--active': activeCallbackPreset === 'custom' }"
                                    @click="toggleCustomCallback"
                                >
                                    {{ t('Custom') }}
                                </button>
                            </div>

                            <div v-if="scheduleCallback" class="cd-callback-box mt-2">
                                <div class="mb-2">
                                    <input
                                        type="datetime-local"
                                        v-model="callbackDate"
                                        class="form-control form-control-sm cd-input"
                                    >
                                </div>
                                <input
                                    type="text"
                                    v-model="callbackNote"
                                    class="form-control form-control-sm cd-input"
                                    :placeholder="t('Callback reason (default: Wiedervorlage)')"
                                >
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 cd-submit-btn" :disabled="submittingCall">
                            <span v-if="submittingCall" class="spinner-border spinner-border-sm me-2"></span>
                            {{ t('Save Call Activity') }}
                        </button>
                    </form>
                </div>

                <!-- 3. Call & Activity History Card -->
                <div class="cd-section-card mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="cd-section-title">
                            <i class="fas fa-history text-muted me-2"></i>{{ t('Call History & Activities') }}
                        </div>
                        <span class="small text-muted cd-num">{{ activities.length }}</span>
                    </div>

                    <div v-if="!activities.length" class="text-muted small fst-italic py-1">
                        {{ t('No call attempts logged yet.') }}
                    </div>

                    <div v-else class="cd-timeline">
                        <div
                            v-for="act in activities"
                            :key="act.id"
                            class="cd-tl-item"
                        >
                            <span class="cd-tl-dot" :class="timelineDotClass(act)"></span>
                            <div class="cd-tl-content">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div class="d-flex flex-wrap align-items-center gap-1">
                                        <span v-if="act.attempt_number" class="cd-attempt-num cd-num">
                                            #{{ act.attempt_number }}
                                        </span>
                                        <span v-if="!act.is_done" class="badge badge-soft-info">
                                            {{ t('Callback') }}
                                        </span>
                                        <span v-else-if="act.outcome === 'success'" class="badge badge-soft-success">
                                            {{ t('Reached') }}
                                        </span>
                                        <span v-else-if="act.outcome === 'failed'" class="badge badge-soft-warning">
                                            {{ t('Not reached') }}
                                        </span>
                                        <span v-else class="badge badge-soft-secondary">
                                            {{ act.type }}
                                        </span>
                                        <span class="small text-muted ms-1 cd-num">
                                            {{ formatDateTime(act.start_date || act.created_at) }}
                                        </span>
                                    </div>

                                    <button
                                        v-if="canManageActivities && act.type === 'Call'"
                                        type="button"
                                        class="cd-delete-btn"
                                        :title="t('Delete')"
                                        @click="deleteActivity(act.id)"
                                    >
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </div>

                                <div v-if="act.note || !act.outcome" class="cd-tl-note mt-1">
                                    {{ act.note || act.description }}
                                </div>

                                <div v-if="act.user_name" class="cd-tl-user mt-1">
                                    {{ act.user_name }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 4. Quick Notes Card -->
                <div class="cd-section-card">
                    <div class="cd-section-title mb-2">
                        <i class="fas fa-sticky-note text-muted me-2"></i>{{ t('Notes') }}
                    </div>

                    <form v-if="canManageActivities" @submit.prevent="submitNote" class="d-flex gap-2 mb-2">
                        <input
                            type="text"
                            v-model="newNoteText"
                            class="form-control form-control-sm cd-input"
                            :placeholder="t('Add a quick note...')"
                        >
                        <button
                            type="submit"
                            class="btn btn-sm btn-primary flex-shrink-0 px-3"
                            :disabled="submittingNote || !newNoteText.trim()"
                        >
                            {{ t('Save') }}
                        </button>
                    </form>

                    <div v-if="!notes.length && !canManageActivities" class="text-muted small fst-italic py-1">
                        —
                    </div>

                    <div v-if="notes.length" class="d-flex flex-column gap-2 mt-3">
                        <div v-for="note in notes" :key="note.id" class="cd-note-item">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <p class="mb-1 small text-body flex-grow-1" style="min-width: 0; overflow-wrap: anywhere;">{{ note.note }}</p>
                                <button
                                    v-if="canManageActivities"
                                    type="button"
                                    class="cd-delete-btn"
                                    :title="t('Delete')"
                                    @click="deleteNote(note.id)"
                                >
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </div>
                            <div class="text-muted cd-num" style="font-size: 0.72rem;">
                                <span v-if="note.user_name">{{ note.user_name }} · </span>
                                {{ formatDateTime(note.created_at) }}
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 5. Mark as Lost Card (Danger Zone) -->
                <div
                    v-if="canManageActivities && lostStage && !lostStage.is_already_lost"
                    class="cd-section-card cd-lost-card mt-3"
                >
                    <div v-if="!showLostConfirm" class="d-flex align-items-center justify-content-between gap-2">
                        <div class="small text-muted">
                            {{ t('Customer declined all offers?') }}
                        </div>
                        <button
                            type="button"
                            class="cd-lost-trigger-btn flex-shrink-0"
                            @click="showLostConfirm = true"
                        >
                            <i class="fas fa-user-times"></i>
                            <span>{{ t('Not interested / Mark as Lost') }}</span>
                        </button>
                    </div>

                    <div v-else>
                        <div class="cd-section-title text-danger mb-2">
                            <i class="fas fa-exclamation-circle me-2"></i>{{ t('Move to Lost') }}
                        </div>
                        <p class="small text-muted mb-2">
                            {{ t('This contact will be moved to') }}
                            <strong>„{{ lostStage.name }}“</strong>
                            {{ t('and removed from the open call list.') }}
                        </p>
                        <input
                            type="text"
                            v-model="lostReason"
                            class="form-control form-control-sm cd-input mb-2"
                            :placeholder="t('Reason (optional, e.g. no need, other provider...)')"
                        >
                        <div class="d-flex justify-content-end gap-2">
                            <button
                                type="button"
                                class="cd-btn-subtle"
                                :disabled="submittingLost"
                                @click="showLostConfirm = false; lostReason = '';"
                            >
                                {{ t('Cancel') }}
                            </button>
                            <button
                                type="button"
                                class="btn btn-sm btn-danger"
                                :disabled="submittingLost"
                                @click="confirmMarkLost"
                            >
                                <span v-if="submittingLost" class="spinner-border spinner-border-sm me-1"></span>
                                {{ t('Confirm Lost') }}
                            </button>
                        </div>
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
.cd-drawer {
    --bs-offcanvas-width: 460px;
    max-width: 100vw;
    border-left: 1px solid #e2e8f0;
}

.cd-drawer-header {
    background: #ffffff;
    border-bottom: 1px solid #e6ecf2;
    padding: 1rem 1.25rem;
    align-items: flex-start;
}

.cd-drawer-title-wrap {
    min-width: 0;
    flex: 1 1 auto;
}

.cd-drawer-title {
    font-size: 1.02rem;
    font-weight: 600;
    color: #1e293b;
    line-height: 1.3;
}

.cd-lead-avatar {
    width: 38px;
    height: 38px;
    border-radius: 50%;
    background: rgba(63, 128, 234, 0.14);
    color: #3f80ea;
    font-size: 0.85rem;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.cd-stage-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.18rem 0.5rem;
    border-radius: 999px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #475569;
    font-size: 0.73rem;
    font-weight: 500;
}

.cd-stage-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex-shrink: 0;
}

.cd-drawer-body {
    background: #f6f8fb;
    padding: 1rem 1.25rem 1.5rem;
}

.cd-section-card {
    background: #ffffff;
    border: 1px solid #e6ecf2;
    border-radius: 10px;
    padding: 1rem;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
}

.cd-section-title {
    font-size: 0.85rem;
    font-weight: 600;
    color: #1e293b;
    display: flex;
    align-items: center;
}

.cd-num {
    font-variant-numeric: tabular-nums;
}

/* Highlighted Phone Display (selectable, no tel: link) */
.cd-phone-display {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.6rem 0.85rem;
    border-radius: 8px;
    background: #f0f6ff;
    border: 1px solid #c7dcfa;
}

.cd-phone-display-left {
    display: inline-flex;
    align-items: center;
    gap: 0.65rem;
    min-width: 0;
}

.cd-phone-display-icon {
    width: 30px;
    height: 30px;
    border-radius: 7px;
    background: rgba(63, 128, 234, 0.14);
    color: #245ec0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.82rem;
    flex-shrink: 0;
}

.cd-phone-display-number {
    font-size: 1.05rem;
    font-weight: 700;
    color: #1e293b;
    letter-spacing: 0.02em;
    user-select: all;
}

.cd-copy-phone-btn {
    width: 30px;
    height: 30px;
    padding: 0;
    border-radius: 6px;
    border: 1px solid #d5e3f8;
    background: #ffffff;
    color: #475569;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.8rem;
    flex-shrink: 0;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.cd-copy-phone-btn:hover {
    background: #e8f0fe;
    border-color: #9dc0f5;
    color: #1d4ed8;
}

.cd-info-row {
    display: flex;
    align-items: flex-start;
    gap: 0.55rem;
    font-size: 0.82rem;
    color: #475569;
    line-height: 1.45;
}

.cd-info-icon {
    width: 14px;
    margin-top: 3px;
    color: #94a3b8;
    text-align: center;
    flex-shrink: 0;
}

.cd-preferred-box {
    font-size: 0.79rem;
    background: #edf9f1;
    border: 1px solid #c6ebd3;
    color: #1f6b3d;
    border-radius: 7px;
    padding: 0.45rem 0.65rem;
}

.cd-tag-pill {
    display: inline-block;
    padding: 0.18rem 0.55rem;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 500;
    background: #eef6fb;
    color: #1b6f93;
}

.cd-tag-pill--danger {
    background: #fde8e8;
    color: #b42318;
}

/* Soft Action Links */
.cd-btn-subtle {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.35rem 0.7rem;
    border-radius: 7px;
    border: 1px solid #d8e1eb;
    background: #ffffff;
    color: #334155;
    font-size: 0.78rem;
    font-weight: 500;
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease;
}

.cd-btn-subtle:hover {
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #1e293b;
    text-decoration: none;
}

.cd-btn-subtle--primary {
    border-color: #bfd5f8;
    background: #f5f9ff;
    color: #245ec0;
}

.cd-btn-subtle--primary:hover {
    background: #e8f0fe;
    border-color: #9dc0f5;
    color: #1d4ed8;
}

/* Segmented Outcome Switch */
.cd-outcome-track {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4px;
    padding: 4px;
    background: #f1f5f9;
    border-radius: 9px;
}

.cd-outcome-option {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.45rem;
    padding: 0.45rem 0.6rem;
    border-radius: 6px;
    border: 1px solid transparent;
    background: transparent;
    color: #64748b;
    font-size: 0.82rem;
    font-weight: 500;
    cursor: pointer;
    transition: all 0.15s ease;
}

.cd-outcome-option:hover:not(.cd-outcome-option--failed):not(.cd-outcome-option--success) {
    color: #334155;
}

.cd-outcome-option--failed {
    background: #ffffff;
    border-color: #e5a54b;
    color: #8a4f00;
    font-weight: 600;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.06);
}

.cd-outcome-option--success {
    background: #ffffff;
    border-color: #4bbf73;
    color: #166534;
    font-weight: 600;
    box-shadow: 0 1px 2px rgba(16, 24, 40, 0.06);
}

/* Quick Callback Pills */
.cd-pill-chip {
    border-radius: 999px;
    padding: 0.22rem 0.65rem;
    font-size: 0.74rem;
    font-weight: 500;
    background: #f8fafc;
    border: 1px solid #dbe3ec;
    color: #475569;
    cursor: pointer;
    transition: all 0.15s ease;
}

.cd-pill-chip:hover {
    background: #eef2f7;
    color: #1e293b;
}

.cd-pill-chip--active {
    background: #eef4ff;
    border-color: #3f80ea;
    color: #245ec0;
    font-weight: 600;
}

.cd-callback-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 0.65rem;
}

.cd-input {
    border-color: #dbe3ec;
    border-radius: 7px;
}

.cd-input:focus {
    border-color: #3f80ea;
    box-shadow: 0 0 0 2px rgba(63, 128, 234, 0.15);
}

.cd-submit-btn {
    border-radius: 8px;
    padding: 0.5rem 1rem;
    font-weight: 500;
}

/* Clean Timeline */
.cd-timeline {
    position: relative;
    padding-left: 1.15rem;
}

.cd-timeline::before {
    content: '';
    position: absolute;
    left: 5px;
    top: 6px;
    bottom: 6px;
    width: 2px;
    background: #e6ecf2;
}

.cd-tl-item {
    position: relative;
    padding-bottom: 0.85rem;
}

.cd-tl-item:last-child {
    padding-bottom: 0;
}

.cd-tl-dot {
    position: absolute;
    left: -1.15rem;
    top: 5px;
    width: 12px;
    height: 12px;
    border-radius: 50%;
    background: #ffffff;
    border: 2.5px solid #94a3b8;
}

.cd-tl-dot--success { border-color: #4bbf73; }
.cd-tl-dot--warning { border-color: #e5a54b; }
.cd-tl-dot--info { border-color: #3f80ea; }
.cd-tl-dot--neutral { border-color: #94a3b8; }

.cd-tl-content {
    min-width: 0;
}

.cd-attempt-num {
    font-size: 0.72rem;
    font-weight: 600;
    color: #475569;
    background: #f1f5f9;
    border-radius: 4px;
    padding: 0.1rem 0.35rem;
}

.cd-tl-note {
    font-size: 0.8rem;
    color: #334155;
    background: #f8fafc;
    border-radius: 6px;
    padding: 0.35rem 0.55rem;
}

.cd-tl-user {
    font-size: 0.73rem;
    color: #64748b;
}

.cd-delete-btn {
    border: 0;
    background: transparent;
    color: #94a3b8;
    opacity: 0.65;
    padding: 2px 4px;
    line-height: 1;
    cursor: pointer;
    flex-shrink: 0;
    transition: color 0.15s ease, opacity 0.15s ease;
}

.cd-delete-btn:hover {
    color: #d9534f;
    opacity: 1;
}

.cd-note-item {
    background: #f8fafc;
    border: 1px solid #e6ecf2;
    border-radius: 7px;
    padding: 0.55rem 0.7rem;
}

.cd-drawer-skeleton {
    border-radius: 10px;
    background: linear-gradient(90deg, #e8edf3 25%, #f4f7fb 50%, #e8edf3 75%);
    background-size: 200% 100%;
    animation: cd-drawer-shimmer 1.2s ease-in-out infinite;
}

@keyframes cd-drawer-shimmer {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}

.cd-lost-card {
    border-color: #f3d0cf;
    background: #fffafa;
}

.cd-lost-trigger-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.32rem 0.65rem;
    border-radius: 7px;
    border: 1px solid #eab3b1;
    background: #ffffff;
    color: #b42318;
    font-size: 0.76rem;
    font-weight: 500;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease;
}

.cd-lost-trigger-btn:hover {
    background: #fef2f2;
    border-color: #d9534f;
}

/* Lead Assignment Bar */
.cd-drawer-assign-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.65rem;
    padding: 0.5rem 0.7rem;
    border-radius: 8px;
    background: #f8fafc;
    border: 1px solid #e6ecf2;
}

.cd-drawer-assign-avatar {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.68rem;
    font-weight: 700;
    flex-shrink: 0;
}

.cd-drawer-assign-avatar.is-me {
    background: #3f80ea;
    color: #ffffff;
}

.cd-drawer-assign-avatar.is-other {
    background: #cbd5e1;
    color: #334155;
}

.cd-drawer-assign-avatar.is-empty {
    background: #e2e8f0;
    color: #64748b;
}
</style>
