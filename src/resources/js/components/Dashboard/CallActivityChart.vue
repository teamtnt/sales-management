<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Chart from 'chart.js/auto';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    chartData: {
        type: Object,
        required: true,
        default: () => ({ labels: [], successful: [], failed: [] }),
    },
});

const canvasRef = ref(null);
let chartInstance = null;

const hasAnyCalls = computed(() => {
    const s = (props.chartData?.successful || []).reduce((sum, n) => sum + Number(n || 0), 0);
    const f = (props.chartData?.failed || []).reduce((sum, n) => sum + Number(n || 0), 0);
    return s + f > 0;
});

const renderChart = () => {
    if (!canvasRef.value) return;

    const ctx = canvasRef.value.getContext('2d');
    if (chartInstance) {
        chartInstance.destroy();
        chartInstance = null;
    }

    chartInstance = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: props.chartData?.labels || [],
            datasets: [
                {
                    label: t('Reached'),
                    data: props.chartData?.successful || [],
                    backgroundColor: '#4BBF73',
                    borderRadius: 3,
                    barPercentage: 0.7,
                },
                {
                    label: t('Not reached'),
                    data: props.chartData?.failed || [],
                    backgroundColor: '#E5A54B',
                    borderRadius: 3,
                    barPercentage: 0.7,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: true,
                    position: 'bottom',
                    labels: {
                        boxWidth: 12,
                        usePointStyle: true,
                    },
                },
                tooltip: {
                    mode: 'index',
                    intersect: false,
                },
            },
            scales: {
                x: {
                    stacked: true,
                    grid: {
                        display: false,
                    },
                    ticks: {
                        maxTicksLimit: 10,
                    },
                },
                y: {
                    stacked: true,
                    beginAtZero: true,
                    ticks: {
                        precision: 0,
                    },
                    grid: {
                        color: 'rgba(0, 0, 0, 0.05)',
                    },
                },
            },
        },
    });
};

onMounted(() => {
    renderChart();
});

watch(
    () => props.chartData,
    () => {
        renderChart();
    },
    { deep: true }
);

onBeforeUnmount(() => {
    if (chartInstance) {
        chartInstance.destroy();
        chartInstance = null;
    }
});
</script>

<template>
    <div class="position-relative" style="height: 220px;">
        <canvas ref="canvasRef"></canvas>
        <div
            v-if="!hasAnyCalls"
            class="position-absolute top-50 start-50 translate-middle text-center text-muted small pe-none"
        >
            <i class="fas fa-phone-slash fa-lg mb-2 d-block opacity-50"></i>
            {{ t('No calls logged in this period yet') }}
        </div>
    </div>
</template>
