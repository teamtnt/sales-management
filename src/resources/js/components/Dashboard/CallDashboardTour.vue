<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    modelValue: {
        type: Boolean,
        default: false,
    },
    steps: {
        type: Array,
        required: true,
        default: () => [],
    },
});

const emit = defineEmits(['update:modelValue', 'completed']);

const currentIndex = ref(0);
const spotlightRect = ref(null);
const popoverRef = ref(null);
const popoverPos = ref({ top: 100, left: 16, centered: true });

let rafId = null;
let settleTimer = null;

const totalSteps = computed(() => props.steps.length);
const currentStep = computed(() => props.steps[currentIndex.value] || null);
const isFirstStep = computed(() => currentIndex.value === 0);
const isLastStep = computed(() => currentIndex.value >= totalSteps.value - 1);

const spotlightStyle = computed(() => {
    if (!spotlightRect.value) {
        return { display: 'none' };
    }
    const r = spotlightRect.value;
    return {
        top: `${r.top}px`,
        left: `${r.left}px`,
        width: `${r.width}px`,
        height: `${r.height}px`,
    };
});

const popoverStyle = computed(() => {
    if (popoverPos.value.centered) {
        return {
            top: '50%',
            left: '50%',
            transform: 'translate(-50%, -50%)',
        };
    }
    return {
        top: `${popoverPos.value.top}px`,
        left: `${popoverPos.value.left}px`,
        transform: 'none',
    };
});

const findTargetEl = (step) => {
    if (!step) return null;
    if (step.target) {
        const el = document.querySelector(step.target);
        if (el) return el;
    }
    if (step.fallbackTarget) {
        return document.querySelector(step.fallbackTarget);
    }
    return null;
};

const updateGeometry = () => {
    if (!props.modelValue || !currentStep.value) return;

    const el = findTargetEl(currentStep.value);
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const margin = 12;
    const pad = 8;

    if (!el) {
        spotlightRect.value = null;
        popoverPos.value = { top: vh / 2, left: vw / 2, centered: true };
        return;
    }

    const rect = el.getBoundingClientRect();
    const sTop = Math.max(4, rect.top - pad);
    const sLeft = Math.max(4, rect.left - pad);
    const sRight = Math.min(vw - 4, rect.right + pad);
    const sBottom = Math.min(vh - 4, rect.bottom + pad);

    spotlightRect.value = {
        top: sTop,
        left: sLeft,
        width: Math.max(24, sRight - sTop + sTop - sLeft),
        height: Math.max(24, sBottom - sTop),
    };

    const popEl = popoverRef.value;
    const popW = popEl ? popEl.offsetWidth : Math.min(370, vw - 24);
    const popH = popEl ? popEl.offsetHeight : 230;

    const spaceBelow = vh - sBottom - margin;
    const spaceAbove = sTop - margin;

    let top;
    let centered = false;

    if (spaceBelow >= popH + 10) {
        top = sBottom + 12;
    } else if (spaceAbove >= popH + 10) {
        top = sTop - popH - 12;
    } else if (spaceBelow >= spaceAbove && spaceBelow >= 140) {
        top = Math.min(vh - popH - margin, sBottom + 10);
    } else if (spaceAbove >= 140) {
        top = Math.max(margin, sTop - popH - 10);
    } else {
        centered = true;
        top = vh / 2;
    }

    let left = sLeft + (spotlightRect.value.width - popW) / 2;
    left = Math.max(margin, Math.min(vw - popW - margin, left));

    popoverPos.value = { top, left, centered };
};

const scheduleGeometryUpdate = () => {
    if (rafId) cancelAnimationFrame(rafId);
    rafId = requestAnimationFrame(() => {
        updateGeometry();
    });
};

const focusStep = async () => {
    await nextTick();
    const el = findTargetEl(currentStep.value);
    if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
    }
    updateGeometry();
    clearTimeout(settleTimer);
    settleTimer = setTimeout(() => {
        updateGeometry();
    }, 320);
};

const closeTour = (finished = false) => {
    emit('update:modelValue', false);
    if (finished) {
        emit('completed');
    }
};

const nextStep = () => {
    if (isLastStep.value) {
        closeTour(true);
    } else {
        currentIndex.value += 1;
    }
};

const prevStep = () => {
    if (!isFirstStep.value) {
        currentIndex.value -= 1;
    }
};

const goToStep = (idx) => {
    if (idx >= 0 && idx < totalSteps.value) {
        currentIndex.value = idx;
    }
};

const handleKeydown = (e) => {
    if (!props.modelValue) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        closeTour(false);
    } else if (e.key === 'ArrowRight') {
        e.preventDefault();
        nextStep();
    } else if (e.key === 'ArrowLeft') {
        e.preventDefault();
        prevStep();
    }
};

watch(
    () => props.modelValue,
    (open) => {
        if (open) {
            currentIndex.value = 0;
            focusStep();
        } else {
            spotlightRect.value = null;
        }
    }
);

watch(currentIndex, () => {
    if (props.modelValue) {
        focusStep();
    }
});

onMounted(() => {
    window.addEventListener('resize', scheduleGeometryUpdate, { passive: true });
    window.addEventListener('scroll', scheduleGeometryUpdate, { passive: true, capture: true });
    window.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('resize', scheduleGeometryUpdate);
    window.removeEventListener('scroll', scheduleGeometryUpdate, { capture: true });
    window.removeEventListener('keydown', handleKeydown);
    if (rafId) cancelAnimationFrame(rafId);
    clearTimeout(settleTimer);
});
</script>

<template>
    <Teleport to="body">
        <div v-if="modelValue && currentStep" class="cd-tour-root" role="dialog" aria-modal="true" :aria-label="currentStep.title">
            <!-- Click-catch backdrop -->
            <div class="cd-tour-backdrop" @click="closeTour(false)"></div>

            <!-- Spotlight cutout frame -->
            <div class="cd-tour-spotlight" :style="spotlightStyle"></div>

            <!-- Popover card -->
            <div ref="popoverRef" class="cd-tour-popover" :style="popoverStyle">
                <div class="cd-tour-header">
                    <span class="cd-tour-step-pill cd-num">
                        {{ t('Step') }} {{ currentIndex + 1 }} {{ t('of') }} {{ totalSteps }}
                    </span>
                    <button
                        type="button"
                        class="btn-close cd-tour-close"
                        :aria-label="t('Close')"
                        @click="closeTour(false)"
                    ></button>
                </div>

                <div class="cd-tour-body">
                    <h6 class="cd-tour-title">{{ currentStep.title }}</h6>
                    <p class="cd-tour-desc">{{ currentStep.description }}</p>
                    <ul v-if="currentStep.bullets && currentStep.bullets.length" class="cd-tour-list">
                        <li v-for="(bullet, bIdx) in currentStep.bullets" :key="bIdx">
                            <span class="cd-tour-bullet-dot"></span>
                            <span>{{ bullet }}</span>
                        </li>
                    </ul>
                </div>

                <div class="cd-tour-footer">
                    <div class="cd-tour-dots" role="tablist" :aria-label="t('Tour steps')">
                        <button
                            v-for="(s, idx) in steps"
                            :key="idx"
                            type="button"
                            class="cd-tour-dot"
                            :class="{ 'cd-tour-dot--active': idx === currentIndex }"
                            :title="s.title"
                            :aria-label="`${t('Step')} ${idx + 1}`"
                            @click="goToStep(idx)"
                        ></button>
                    </div>

                    <div class="d-flex align-items-center gap-2">
                        <button
                            v-if="!isFirstStep"
                            type="button"
                            class="cd-tour-btn-back"
                            @click="prevStep"
                        >
                            {{ t('Back') }}
                        </button>
                        <button
                            type="button"
                            class="btn btn-sm btn-primary cd-tour-btn-next"
                            @click="nextStep"
                        >
                            {{ isLastStep ? t('Finish') : t('Next') }}
                            <i v-if="!isLastStep" class="fas fa-arrow-right ms-1"></i>
                            <i v-else class="fas fa-check ms-1"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
.cd-tour-root {
    position: fixed;
    inset: 0;
    z-index: 1080;
}

.cd-tour-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1081;
    background: transparent;
}

.cd-tour-spotlight {
    position: fixed;
    z-index: 1082;
    border-radius: 10px;
    border: 2px solid #3f80ea;
    box-shadow: 0 0 0 9999px rgba(15, 23, 42, 0.56), 0 0 0 4px rgba(63, 128, 234, 0.25);
    pointer-events: none;
    transition: top 0.22s ease, left 0.22s ease, width 0.22s ease, height 0.22s ease;
}

.cd-tour-popover {
    position: fixed;
    z-index: 1085;
    width: 375px;
    max-width: calc(100vw - 24px);
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    box-shadow: 0 18px 40px rgba(15, 23, 42, 0.24);
    padding: 1rem 1.1rem;
    transition: top 0.22s ease, left 0.22s ease;
}

.cd-tour-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.6rem;
}

.cd-tour-step-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.2rem 0.55rem;
    border-radius: 999px;
    background: rgba(63, 128, 234, 0.12);
    color: #245ec0;
    font-size: 0.72rem;
    font-weight: 600;
}

.cd-tour-close {
    font-size: 0.72rem;
}

.cd-tour-title {
    font-size: 0.96rem;
    font-weight: 600;
    color: #1e293b;
    margin-bottom: 0.35rem;
}

.cd-tour-desc {
    font-size: 0.83rem;
    color: #475569;
    line-height: 1.5;
    margin-bottom: 0;
}

.cd-tour-list {
    list-style: none;
    padding: 0;
    margin: 0.65rem 0 0;
    display: flex;
    flex-direction: column;
    gap: 0.38rem;
}

.cd-tour-list li {
    display: flex;
    align-items: flex-start;
    gap: 0.5rem;
    font-size: 0.8rem;
    color: #334155;
    line-height: 1.4;
}

.cd-tour-bullet-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #3f80ea;
    margin-top: 6px;
    flex-shrink: 0;
}

.cd-tour-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    margin-top: 0.95rem;
    padding-top: 0.75rem;
    border-top: 1px solid #eef2f6;
}

.cd-tour-dots {
    display: flex;
    align-items: center;
    gap: 5px;
}

.cd-tour-dot {
    width: 7px;
    height: 7px;
    padding: 0;
    border: 0;
    border-radius: 999px;
    background: #cbd5e1;
    cursor: pointer;
    transition: width 0.15s ease, background-color 0.15s ease;
}

.cd-tour-dot--active {
    width: 18px;
    background: #3f80ea;
}

.cd-tour-btn-back {
    border: 1px solid #dbe3ec;
    background: #ffffff;
    color: #475569;
    font-size: 0.78rem;
    font-weight: 500;
    border-radius: 7px;
    padding: 0.3rem 0.65rem;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
}

.cd-tour-btn-back:hover {
    background: #f1f5f9;
    color: #1e293b;
}

.cd-tour-btn-next {
    border-radius: 7px;
    font-size: 0.78rem;
    font-weight: 500;
    padding: 0.32rem 0.75rem;
}

.cd-num {
    font-variant-numeric: tabular-nums;
}
</style>
