<script setup>
import { computed } from "vue";
import LeadDetails from "./LeadDetails.vue";
import { inject } from "vue";

//SVG Icons
import User from "../SVG/User.vue";
import Mail from "../SVG/Mail.vue";
import Phone from "../SVG/Phone.vue";
import Tag from "../SVG/Tag.vue";

const props = defineProps({
    lead: {
        type: Object,
        required: true
    },
    campaign: {
        type: Object,
        required: true
    },
    stage: {
        type: Object,
        required: false,
        default: () => ({})
    }
})

const parseDate = (dateString) => {
    if (!dateString) return null;
    if (typeof dateString === 'string' && !dateString.includes('T') && !dateString.includes('Z') && !dateString.includes('+')) {
        return new Date(dateString.trim().replace(' ', 'T') + 'Z');
    }
    return new Date(dateString);
};

const nextCallActivityDate = computed(() => {
    const dateString = props.lead?.next_call_activity?.start_date;

    if (!dateString) return null;

    const date = parseDate(dateString);
    const formatter = new Intl.DateTimeFormat('de-DE', {
        day: 'numeric',
        month: '2-digit',
        year: 'numeric',
        hour: 'numeric',
        minute: 'numeric',
    });

    return formatter.format(date);
});

const leadCreatedDate = computed(() => {
    const dateString = props.lead?.created_at;

    // console.log('Lead data:', props.lead); // Debug log
    // console.log('Created at:', dateString); // Debug log

    if (!dateString) return null;

    const date = parseDate(dateString);
    const formatter = new Intl.DateTimeFormat('de-DE', {
        day: 'numeric',
        month: '2-digit',
        year: 'numeric',
    });

    return formatter.format(date);
});

const data = inject('data');

import axios from "axios";

const emit = defineEmits(['lead-deleted']);

const createOfferUrl = computed(() => {
    if (!data?.createOfferUrl) return null;
    const params = new URLSearchParams({
        company_id: props.lead.contact?.uuid ?? '',
        bsha_lead_id: props.lead.id,
        bsha_campaign_id: props.campaign.id,
    });
    return `${data.createOfferUrl}?${params.toString()}`;
});

const deleteLead = async () => {
    if (!confirm('Sind Sie sicher, dass Sie diesen Lead löschen möchten?')) {
        return;
    }
    try {
        const url = data.route.leads.destroy.replace(':leadId', props.lead.id);
        const response = await axios.delete(url);
        if (response.status === 200) {
            window.notyf.open({
                type: 'success',
                message: 'Lead deleted successfully!',
                duration: '2500',
                ripple: true,
                position: 'bottom right',
                dismissible: true
            });
            emit('lead-deleted', props.lead.id);
        }
    } catch (error) {
        console.error('Error deleting lead:', error);
        window.notyf.open({
            type: 'danger',
            message: 'Failed to delete lead.',
            duration: '2500',
            ripple: true,
            position: 'bottom right',
            dismissible: true
        });
    }
};

const isPhoneCallStage = computed(() => {
    const val = props.stage?.properties?.phone_call;
    return val == 1 || val === true || val === 'on';
});

const callAttempts = computed(() => {
    if (!props.lead.activities || !props.lead.activities.length) {
        return [];
    }
    return props.lead.activities.filter(
        activity => activity.type === 'Call' &&
        (activity.is_done == 1 || activity.is_done === true) &&
        activity.description &&
        (activity.description.startsWith('Telefonat erfolgreich') || activity.description.startsWith('Telefonat nicht erfolgreich'))
    );
});

const failedAttemptsCount = computed(() => {
    return callAttempts.value.filter(
        activity => activity.description.startsWith('Telefonat nicht erfolgreich')
    ).length;
});

const successfulCallActivity = computed(() => {
    return callAttempts.value.find(
        activity => activity.description.startsWith('Telefonat erfolgreich')
    ) || null;
});

const lastAttemptDate = computed(() => {
    const latest = callAttempts.value[0];
    if (!latest || !latest.start_date) {
        return null;
    }
    const date = parseDate(latest.start_date);
    return new Intl.DateTimeFormat('de-DE', {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
});

const phoneCallStatus = computed(() => {
    return successfulCallActivity.value ? 'Telefonat erfolgreich' : null;
});

const logCallActivity = async (isSuccessful) => {
    const description = isSuccessful ? 'Telefonat erfolgreich' : 'Telefonat nicht erfolgreich';
    try {
        const url = data.route.activities.store.replace(':leadId', props.lead.id);
        const response = await axios.post(url, {
            lead_id: props.lead.id,
            activity_type: 'Call',
            description: description,
            is_done: 1
        });

        if (response.status === 200) {
            if (!props.lead.activities) {
                props.lead.activities = [];
            }

            props.lead.activities.unshift(response.data.leadActivity);
            props.lead.activities = [...props.lead.activities];

            window.notyf.open({
                type: 'success',
                message: isSuccessful ? 'Telefonat erfolgreich gespeichert!' : 'Anrufversuch gespeichert!',
                duration: '2500',
                ripple: true,
                position: 'bottom right',
                dismissible: true
            });
        }
    } catch (error) {
        console.error('Error logging call activity:', error);
        window.notyf.open({
            type: 'danger',
            message: 'Aktivität konnte nicht gespeichert werden.',
            duration: '2500',
            ripple: true,
            position: 'bottom right',
            dismissible: true
        });
    }
};
const enableDragDrop = computed(() => {
    const val = props.campaign.settings?.enable_drag_drop;
    if (val === undefined || val === null) {
        return true;
    }
    return val == 1 || val === true || val === '1' || val === 'on';
});

const isEmailMissing = computed(() => {
    return !props.lead.contact?.email;
});

const isUnsubscribed = computed(() => {
    const contactTags = props.lead.contact?.tags || [];
    const leadTags = props.lead.tags || [];
    const allTags = [...contactTags, ...leadTags];
    return allTags.some(tag => tag.name && tag.name.toLowerCase() === 'unsubscribed');
});

const isPhoneCallCompleted = computed(() => {
    return isPhoneCallStage.value && !!phoneCallStatus.value;
});

const phoneCallCompletedDate = computed(() => {
    const callActivity = successfulCallActivity.value;
    if (!callActivity || !callActivity.start_date) {
        return null;
    }
    const date = parseDate(callActivity.start_date);
    const formatter = new Intl.DateTimeFormat('de-DE', {
        day: 'numeric',
        month: '2-digit',
        year: 'numeric',
        hour: 'numeric',
        minute: 'numeric',
    });
    return formatter.format(date);
});

// Contact channel the customer picked on the web inquiry form
const prefersEmail = computed(() => {
    return ['email', 'email_and_phone'].includes(props.lead.preferred_contact_method);
});

const prefersPhone = computed(() => {
    return ['phone', 'email_and_phone'].includes(props.lead.preferred_contact_method);
});

const preferredContactLabel = computed(() => {
    return {
        email: 'E-Mail',
        phone: 'Telefon',
        email_and_phone: 'E-Mail oder Telefon',
    }[props.lead.preferred_contact_method] ?? null;
});

const cardStyle = computed(() => {
    if (isUnsubscribed.value) {
        return 'border-left: 5px solid var(--bs-danger, #ef4444) !important; background-color: #fef2f2 !important; opacity: 0.85;';
    }
    if (isEmailMissing.value) {
        return 'border: 1px solid var(--bs-red) !important; background-color: #d9534f0a !important;';
    }
    if (isPhoneCallCompleted.value) {
        return 'border: 1px solid var(--bs-green) !important; background-color: #4bbf730f !important;';
    }
    return '';
});

const cardClass = computed(() => {
    if (isUnsubscribed.value) {
        return 'is-unsubscribed';
    }
    if (isEmailMissing.value || isPhoneCallCompleted.value) {
        return '';
    }
    return 'bg-light';
});

</script>

<template>
    <div class="lead-item card mb-3 p-2 border gap-1"
         :class="cardClass"
         :style="cardStyle"
         :data-lead-id="lead.id">
        <!-- Drag Handle -->
        <span v-if="enableDragDrop"
              class="drag-handle"
              style="
            display: inline-block;
            width: 20px;
            cursor: grab;
            margin-bottom: 5px;">
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="feather feather-move align-middle" style="pointer-events: none;"><polyline points="5 9 2 12 5 15"></polyline><polyline points="9 5 12 2 15 5"></polyline><polyline points="15 19 12 22 9 19"></polyline><polyline points="19 9 22 12 19 15"></polyline><line x1="2" y1="12" x2="22" y2="12"></line><line x1="12" y1="2" x2="12" y2="22"></line></svg>
        </span>

        <div class="d-flex align-items-center">
            <User class="flex-shrink-0"/>
            <span class="ms-2 lead-name">
                <a target="_blank" :href="data.route.contacts.edit.replace(':contactId', lead.contact.id)">
                    {{ lead.contact?.firstname }} {{ lead.contact?.lastname }}
                </a>
            </span>
        </div>
        <div class="d-flex align-items-center" :class="isEmailMissing ? 'text-danger' : ''">
            <Mail class="flex-shrink-0" :class="{ 'text-success': prefersEmail && !isEmailMissing }" />
            <span v-if="!isEmailMissing" class="ms-2 lead-email">{{ lead.contact?.email }}</span>
            <span v-else class="ms-2 lead-email">E-Mail fehlt</span>
        </div>
        <div class="d-flex align-items-center">
            <Phone class="flex-shrink-0" :class="{ 'text-success': prefersPhone }" />
            <span class="ms-2">{{ lead.contact?.phone}}</span>
        </div>
        <div v-if="preferredContactLabel" class="lead-contact-preference">
            <div class="d-flex align-items-center" style="gap: 6px;">
                <Mail v-if="prefersEmail" :width="14" :height="14" class="flex-shrink-0" />
                <Phone v-if="prefersPhone" :width="14" :height="14" class="flex-shrink-0" />
                <span>Bevorzugt: <strong>{{ preferredContactLabel }}</strong></span>
            </div>
            <div v-if="prefersPhone && lead.preferred_contact_time" class="lead-contact-preference__time">
                Erreichbar: {{ lead.preferred_contact_time }}
            </div>
        </div>
        <div v-if="lead.contact?.tags.length > 0" class="d-flex align-items-center">
            <Tag class="me-2 flex-shrink-0" />
            <ul class="list-unstyled d-flex flex-wrap m-0" style="gap: 2px 3px;">
                <li v-for="tag in lead.contact.tags" :key="tag.id" class="badge rounded-pill fw-light" :class="tag.name && tag.name.toLowerCase() === 'unsubscribed' ? 'bg-danger' : 'bg-info'">{{ tag.name }}</li>
            </ul>
        </div>
        <div v-if="lead?.tags.length > 0 " class="d-flex align-items-center">
            <Tag class="me-2 flex-shrink-0" />
            <ul class="list-unstyled d-flex flex-wrap m-0 lead-tags mt-3" style="gap: 2px 3px;">
                <li v-for="tag in lead.tags" :key="tag.id" class="badge rounded-pill fw-light" :class="tag.name && tag.name.toLowerCase() === 'unsubscribed' ? 'bg-danger' : 'bg-success'">{{ tag.name }}</li>
            </ul>
        </div>
        <div v-if="lead.next_call_activity" class="d-flex align-items-center text-nowrap text-muted" style="font-size: 0.8rem; gap: 4px;">
            <span :class="(!isPhoneCallStage && phoneCallCompletedDate) ? 'text-success' : ''" class="d-flex align-items-center">
                <Phone :width="14" :height="14" />
            </span>
            <span>{{ nextCallActivityDate }}</span>
            <template v-if="!isPhoneCallStage && phoneCallCompletedDate">
                <span>•</span>
                <span class="text-success d-inline-flex align-items-center">
                    <i class="fas fa-check me-1" style="font-size: 0.75rem;"></i>
                    Telefonat geführt
                </span>
            </template>
        </div>
        <div v-if="leadCreatedDate" class="d-flex align-items-center mt-2 pt-2 border-top">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="flex-shrink-0">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="16" y1="2" x2="16" y2="6"></line>
                <line x1="8" y1="2" x2="8" y2="6"></line>
                <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg>
            <span class="ms-2 text-muted" style="font-size: 0.85rem;">
                Created: {{ leadCreatedDate }}
            </span>
        </div>
        <a
            v-if="createOfferUrl"
            :href="createOfferUrl"
            target="_blank"
            class="btn btn-sm btn-outline-primary mt-2"
            title="Neues Angebot erstellen"
        >
            + Neues Angebot
        </a>

        <!-- Phone Call Stage UI -->
        <div v-if="isPhoneCallStage" class="mt-2 border-top pt-2">
            <div v-if="callAttempts.length > 0" class="d-flex justify-content-between align-items-center text-muted mb-2" style="font-size: 0.78rem;">
                <span>{{ callAttempts.length }} {{ callAttempts.length === 1 ? 'Versuch' : 'Versuche' }}</span>
                <span v-if="lastAttemptDate">Letzter: {{ lastAttemptDate }}</span>
            </div>
            <div v-if="phoneCallStatus" class="d-flex flex-column align-items-center gap-1">
                <span class="text-success fw-bold" style="font-size: 0.85rem;">
                    Erreicht: {{ phoneCallCompletedDate }}
                </span>
                <div class="d-flex gap-1 w-100">
                    <span class="badge flex-grow-1 py-2 fs-7 bg-success d-flex align-items-center justify-content-center">
                        <i class="fas me-1 fa-phone-alt"></i>
                        {{ phoneCallStatus }}
                    </span>
                    <button @click="logCallActivity(false)" class="btn btn-sm btn-outline-warning py-1" title="Weiteren Anrufversuch protokollieren">
                        +1
                    </button>
                </div>
            </div>
            <div v-else class="d-flex gap-1">
                <button @click="logCallActivity(false)" class="btn btn-sm btn-outline-warning flex-grow-1 py-1" title="Nicht erreicht">
                    <i class="fas fa-phone-slash me-1"></i>
                    <span>Nicht erreicht</span>
                    <span v-if="failedAttemptsCount > 0" class="badge bg-warning text-dark ms-1">{{ failedAttemptsCount }}</span>
                </button>
                <button @click="logCallActivity(true)" class="btn btn-sm btn-success flex-grow-1 py-1" title="Telefonat erfolgreich">
                    <i class="fas fa-phone-alt me-1"></i> Erreicht
                </button>
            </div>
        </div>

        <span class="delete-icon" @click="deleteLead" title="Lead löschen">
            <i class="fas fa-trash text-danger" style="font-size: 1.1rem; vertical-align: middle;"></i>
        </span>
        <LeadDetails :lead-id="lead.id" :campaign-id="campaign.id" :key="lead.contact.id"/>
    </div>
</template>

<style lang="scss">
    .lead-item {
        transition: opacity 0.2s ease, border-color 0.2s ease;
        &.is-unsubscribed:hover {
            opacity: 1 !important;
        }
    }
    .lead-contact-preference {
        margin-top: 2px;
        padding: 6px 8px;
        border-left: 3px solid #4bbf73;
        border-radius: 4px;
        background-color: #4bbf731a;
        color: #1f6b3d;
        font-size: 0.8rem;
        line-height: 1.35;
    }
    .lead-contact-preference__time {
        padding-left: 20px;
        color: #3f5f4b;
        overflow-wrap: anywhere;
    }
    .drag-handle {
        color: #a7a7a7;
        &:hover {
            color: rgb(60 60 60);
        }
    }
</style>
