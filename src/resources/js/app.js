import './bootstrap';

// jQuery
import $ from 'jquery';

window.jQuery = window.$ = $

// Vue 3
import {createApp} from 'vue/dist/vue.esm-bundler.js';
import {createI18n} from 'vue-i18n'
import mitt from 'mitt';

// Translations
import deTranslations from '../lang/de.json';
import enTranslations from '../lang/en.json';

const detectedLocale = (document.documentElement.lang || 'en')
    .trim()
    .substring(0, 2)
    .toLowerCase() || 'en';

const i18n = createI18n({
    legacy: false,
    globalInjection: true,
    locale: detectedLocale,
    fallbackLocale: 'en',
    missingWarn: false,
    fallbackWarn: false,
    messages: {
        de: deTranslations,
        en: enTranslations,
    },
});

// Components
import WorkFlow from './components/Workflow/WorkFlow.vue';
import ShowWorkFlow from './components/Workflow/ShowWorkFlow.vue';
import PipelineStageRepeater from "./components/PipelineStageRepeater/PipelineStageRepeater.vue";
import TextArea from "./components/TextareaWithPlaceholders/TextArea.vue";
import MultiSelectList from "./components/MultiSelectList/MultiSelectList.vue";
import Notes from "./components/Notes/Notes.vue";
import Activities from "./components/Notes/Activities.vue";
import OpenClicksChart from "./components/Dashboard/OpenClicksChart.vue";
import CallDashboard from "./components/Dashboard/CallDashboard.vue";
import LeadCampaign from "./components/Lead/LeadCampaign.vue";

const emitter = mitt();
const app = createApp({
    components: {
        WorkFlow,
        ShowWorkFlow,
        PipelineStageRepeater,
        TextArea,
        MultiSelectList,
        Notes,
        Activities,
        OpenClicksChart,
        CallDashboard,
        LeadCampaign,
    }
})

app.config.globalProperties.emitter = emitter;
app.config.compilerOptions.whitespace = 'preserve';

app.use(i18n);

if (document.querySelector("#app") !== null) {
    app.mount("#app");
}

// Datatables
import DataTable from 'datatables.net-bs5';
import 'datatables.net-buttons-bs5';
import 'datatables.net-select-bs5';

window.DataTable = DataTable;

// Modules
import './modules/sidebar';
import './modules/feather';
import './modules/notyf';
import './modules/dragula';

