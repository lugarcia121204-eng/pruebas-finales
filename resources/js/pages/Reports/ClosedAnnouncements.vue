<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ref, watch, computed, onBeforeUnmount } from 'vue';
import { CheckCircle2, Download, Filter, ListChecks, Pencil, Search, Trash2 } from 'lucide-vue-next';
import { mdiFileDocumentMultiple } from '@mdi/js';
import { debounce } from 'lodash';
import VueSelect from 'vue-select';
import 'vue-select/dist/vue-select.css';
import DynamicLayout from '@/layouts/DynamicLayout.vue';
import Pagination from '@/Shared/Pagination.vue';
import { alertaExito, alertaPregunta } from '@/utils/alerts.js';
const props = defineProps({
    announcements: Array,
    selectedAnnouncementId: Number,
    localApproved: Object,
    nationalApproved: Object,
    canViewAcademicOfficeHolders: Boolean,
    canManageAcademicOfficeHolders: Boolean,
    canChangeAcademicOfficeHolder: Boolean,
    nationalHolderOnly: Boolean,
    localReportInstitutions: Array,
    academicOfficeHolder: String,
    academicOfficeHolderId: Number,
    academicOfficeHolderHistory: Object,
    holderSearch: String,
});
const sections = computed(() => [...(props.localApproved ? [{ title: 'Aprobados en etapa local', list: props.localApproved, key: 'local' }] : []), ...(props.nationalApproved ? [{ title: 'Aprobados en etapa nacional', list: props.nationalApproved, key: 'national' }] : [])]);
const selected = ref(props.selectedAnnouncementId || '');
const reportInstitution = ref(props.localReportInstitutions?.[0]?.id ?? null);
watch(() => props.selectedAnnouncementId, value => { selected.value = value || ''; });
const filter = () => router.get(route('reports.closed-announcements'), { announcement_id: selected.value || undefined }, { preserveScroll: true });
const page = usePage();
const holderTab = computed(() => props.canViewAcademicOfficeHolders && new URLSearchParams(page.url.split('?')[1]).get('tab') === 'titular');
const tabUrl = tab => route('reports.closed-announcements', {
    announcement_id: props.selectedAnnouncementId || undefined,
    tab,
});
const holderForm = useForm({ name: '' });
const search = ref(props.holderSearch || '');
const rows = ref(props.academicOfficeHolderHistory?.per_page ?? 10);
const rowOptions = [5, 10, 25, 50].map(value => ({ label: `${value} Registros`, value }));
const deleting = ref(false);
const editingId = ref(null);
const editForm = useForm({ name: '' });

function startEditing(entry) {
    editingId.value = entry.id;
    editForm.clearErrors();
    editForm.name = entry.name;
}

function saveEdit() {
    delayedSearch.cancel();
    editForm.patch(route('reports.closed-announcements.academic-office-holder.edit', editingId.value), {
        errorBag: 'holderEdit',
        preserveScroll: true,
        onSuccess: () => { editingId.value = null; },
    });
}

function saveHolder() {
    delayedSearch.cancel();
    holderForm.patch(route('reports.closed-announcements.academic-office-holder.update'), {
        preserveScroll: true,
        onSuccess: () => holderForm.reset('name'),
    });
}

function searchHistory() {
    delayedSearch.cancel();
    router.get(tabUrl('titular'), {
        holder_search: search.value || undefined,
        holder_rows: rows.value === 10 ? undefined : rows.value,
    }, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
    });
}

const delayedSearch = debounce(searchHistory, 500);
onBeforeUnmount(() => delayedSearch.cancel());

function clearFilters() {
    search.value = '';
    rows.value = 10;
    searchHistory();
}

async function deleteHolder(entry) {
    delayedSearch.cancel();
    const stage = props.nationalHolderOnly ? 'nacional' : 'local';
    const confirmed = await alertaPregunta(
        '¿Eliminar registro del historial?',
        entry.id === props.academicOfficeHolderId
            ? `Si eliminas el titular vigente, el acta ${stage} usará el registro anterior o el nombre de la plantilla si no quedan registros.`
            : 'El registro se eliminará permanentemente del historial.',
    );
    if (!confirmed) return;

    router.delete(route('reports.closed-announcements.academic-office-holder.destroy', entry.id), {
        data: {
            announcement_id: props.selectedAnnouncementId,
            holder_search: props.holderSearch,
            holder_rows: props.academicOfficeHolderHistory.per_page,
        },
        preserveScroll: true,
        onStart: () => { deleting.value = true; },
        onFinish: () => { deleting.value = false; },
        onSuccess: () => alertaExito('Registro eliminado', 'Se eliminó el registro del historial de titulares.'),
    });
}
</script>

<template>
    <DynamicLayout>
        <Head title="Reportes de convocatorias cerradas" />
        <div class="space-y-6">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Reportes</h1>
                <p class="mt-2 flex items-center gap-2 text-sm font-semibold text-gray-900">
                    <svg viewBox="0 0 24 24" class="h-4 w-4 shrink-0 fill-[#1B396A]" aria-hidden="true">
                        <path :d="mdiFileDocumentMultiple" />
                    </svg>
                    Listado de docentes aprobados en convocatorias cerradas
                </p>
            </div>
            <nav v-if="canViewAcademicOfficeHolders" aria-label="Secciones de reportes" class="flex flex-wrap gap-4 border-b border-gray-200">
                <Link :href="tabUrl()" :aria-current="!holderTab ? 'page' : undefined"
                    class="border-b-2 px-3 py-2 font-semibold" :class="!holderTab ? 'border-current text-[var(--institutional-primary)]' : 'border-transparent text-gray-600'">
                    Resultados
                </Link>
                <Link :href="tabUrl('titular')" :aria-current="holderTab ? 'page' : undefined"
                    class="border-b-2 px-3 py-2 font-semibold" :class="holderTab ? 'border-current text-[var(--institutional-primary)]' : 'border-transparent text-gray-600'">
                    {{ nationalHolderOnly ? 'Titular de Subdirección Académica · Etapa nacional' : 'Titular de Subdirección Académica' }}
                </Link>
            </nav>
            <template v-if="holderTab">
                <form v-if="canChangeAcademicOfficeHolder" class="space-y-2 rounded-lg border border-gray-200 bg-white p-4 shadow-md" @submit.prevent="saveHolder">
                    <label for="academic-office-holder" class="block text-sm font-semibold text-gray-900">Nombre de la Persona Titular de la Subdirección Académica</label>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <input id="academic-office-holder" v-model.trim="holderForm.name" type="text" required maxlength="150" placeholder="Nombre del nuevo titular"
                            :aria-invalid="Boolean(holderForm.errors.name)" :aria-describedby="holderForm.errors.name ? 'holder-error' : undefined"
                            class="h-10 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-sm text-gray-700 transition hover:bg-gray-50 focus:border-[var(--institutional-primary)] focus:ring-[var(--institutional-primary)]" />
                        <button type="submit" :disabled="holderForm.processing || editForm.processing || deleting || !holderForm.name || holderForm.name === academicOfficeHolder"
                            class="flex h-10 shrink-0 cursor-pointer items-center justify-center gap-2 rounded-lg bg-[var(--institutional-primary)] px-4 text-sm font-medium text-white transition hover:bg-[#0f2347] disabled:cursor-not-allowed disabled:opacity-50">
                            <Pencil class="h-4 w-4" aria-hidden="true" />
                            {{ holderForm.processing ? 'Cambiando…' : 'Cambiar titular' }}
                        </button>
                    </div>
                    <p v-if="holderForm.errors.name" id="holder-error" class="text-sm text-red-700">{{ holderForm.errors.name }}</p>
                    <p v-if="holderForm.recentlySuccessful" role="status" class="text-sm text-green-700">Titular guardado.</p>
                </form>
                <form v-if="academicOfficeHolderHistory" class="rounded-lg border border-gray-200 bg-white p-4 shadow-md" @submit.prevent="searchHistory">
                    <div class="mb-2 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <h2 class="flex items-center gap-2 text-xl font-semibold text-gray-800">
                            <Filter class="h-5 w-5 text-gray-700" aria-hidden="true" /> Filtro de Búsqueda
                        </h2>
                        <button type="button" class="flex cursor-pointer items-center gap-2 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50"
                            @click="clearFilters">
                            <ListChecks class="h-4 w-4" aria-hidden="true" /> Limpiar Filtros
                        </button>
                    </div>
                    <p class="mb-4 text-sm text-gray-500">Buscar titulares por nombre</p>
                    <div class="flex flex-col gap-4 md:flex-row md:items-end">
                        <div class="relative w-full md:flex-1">
                            <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                                <Search class="h-5 w-5 text-[var(--institutional-primary)]" aria-hidden="true" />
                            </div>
                            <input v-model.trim="search" type="search" maxlength="150" aria-label="Buscar titular por nombre" placeholder="Buscar..."
                                class="h-[45px] w-full rounded-lg border border-gray-300 pl-10 pr-3 text-gray-700 transition hover:bg-gray-50 focus:border-[var(--institutional-primary)] focus:ring focus:ring-[var(--institutional-primary)] focus:ring-opacity-20"
                                @input="delayedSearch" />
                        </div>
                        <div class="w-full shrink-0 md:w-52">
                            <VueSelect v-model="rows" :options="rowOptions" :reduce="option => option.value"
                                :searchable="false" :clearable="false" aria-label="Registros por página"
                                placeholder="Registros" class="vue-select-custom" @option:selected="searchHistory" />
                        </div>
                    </div>
                </form>
                <section v-if="academicOfficeHolderHistory" class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-md">
                    <h2 class="border-b border-gray-200 px-5 py-4 text-lg font-semibold text-gray-900">Historial de titulares</h2>
                    <div v-if="academicOfficeHolderHistory.data.length" class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-[var(--institutional-primary)] text-xs font-semibold uppercase text-white">
                            <tr><th scope="col" class="px-5 py-3">Nombre</th><th scope="col" class="px-5 py-3">Fecha de registro</th><th v-if="canManageAcademicOfficeHolders" scope="col" class="px-5 py-3 text-center">Acciones</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="entry in academicOfficeHolderHistory.data" :key="entry.id" class="hover:bg-gray-50">
                                <td class="break-words px-5 py-3">
                                    <form v-if="editingId === entry.id" class="space-y-2" @submit.prevent="saveEdit">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <input v-model.trim="editForm.name" type="text" maxlength="150" required aria-label="Nombre del titular"
                                                :aria-invalid="Boolean(editForm.errors.name)" :aria-describedby="editForm.errors.name ? 'holder-edit-error' : undefined"
                                                class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-[var(--institutional-primary)] focus:ring-[var(--institutional-primary)]" />
                                            <button type="submit" :disabled="editForm.processing || holderForm.processing || deleting || !editForm.name || editForm.name === entry.name"
                                                class="rounded-lg bg-[var(--institutional-primary)] px-3 py-2 text-sm font-medium text-white hover:bg-[#0f2347] disabled:opacity-50">Guardar</button>
                                            <button type="button" :disabled="editForm.processing" class="rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
                                                @click="editingId = null">Cancelar</button>
                                        </div>
                                        <p v-if="editForm.errors.name" id="holder-edit-error" class="text-sm text-red-700">{{ editForm.errors.name }}</p>
                                    </form>
                                    <template v-else>{{ entry.name }}</template>
                                    <span v-if="entry.id === academicOfficeHolderId" class="ml-2 inline-flex rounded-full bg-green-50 px-2 py-1 text-xs font-medium text-green-700">Vigente</span>
                                </td>
                                <td class="px-5 py-3">{{ entry.date }}</td>
                                <td v-if="canManageAcademicOfficeHolders" class="px-5 py-3 text-center">
                                    <div class="flex items-center justify-center gap-2">
                                    <button type="button" title="Modificar" :aria-label="`Modificar registro de ${entry.name}`"
                                        :disabled="editingId === entry.id || deleting || holderForm.processing || editForm.processing"
                                        class="inline-flex cursor-pointer rounded-full border border-current p-2 text-[var(--institutional-primary)] transition hover:bg-[var(--institutional-primary)] hover:text-white disabled:cursor-not-allowed disabled:opacity-50"
                                        @click="startEditing(entry)">
                                        <Pencil class="h-4 w-4" aria-hidden="true" />
                                    </button>
                                    <button type="button" title="Eliminar" :aria-label="`Eliminar registro de ${entry.name}`" :disabled="deleting || holderForm.processing || editForm.processing"
                                        class="inline-flex cursor-pointer rounded-full border border-current p-2 text-red-600 transition hover:bg-red-600 hover:text-white disabled:cursor-not-allowed disabled:opacity-50"
                                        @click="deleteHolder(entry)">
                                        <Trash2 class="h-4 w-4" aria-hidden="true" />
                                    </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else class="p-5 text-center text-sm text-gray-600">{{ holderSearch ? 'No se encontraron titulares con ese nombre.' : 'Aún no hay titulares registrados en esta página.' }}</p>
                    <div v-if="academicOfficeHolderHistory.last_page > 1" class="flex flex-wrap items-center gap-4 border-t border-gray-200 px-5 py-3 text-sm">
                        <Link v-if="academicOfficeHolderHistory.prev_page_url" :href="academicOfficeHolderHistory.prev_page_url" class="font-semibold underline">Anterior</Link>
                        <span>Página {{ academicOfficeHolderHistory.current_page }} de {{ academicOfficeHolderHistory.last_page }}</span>
                        <Link v-if="academicOfficeHolderHistory.next_page_url" :href="academicOfficeHolderHistory.next_page_url" class="font-semibold underline">Siguiente</Link>
                    </div>
                </section>
            </template>
            <template v-else>
            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <label for="report-announcement" class="mb-2 block font-semibold text-gray-900">Convocatoria cerrada</label>
                <select id="report-announcement" v-model="selected" @change="filter" :disabled="!announcements.length" class="w-full rounded-lg border border-gray-300 p-3">
                    <option v-if="!announcements.length" value="">No hay convocatorias cerradas disponibles</option>
                    <option v-for="announcement in announcements" :key="announcement.id" :value="announcement.id">{{ announcement.name }}</option>
                </select>
            </div>
            <template v-if="selectedAnnouncementId">
                <section v-for="section in sections" :key="section.key" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div v-if="section.key === 'local' && localReportInstitutions?.length" class="flex flex-wrap items-center gap-2 px-6 pt-4">
                        <label for="local-report-institution" class="text-sm font-medium text-gray-700">Institución del PDF</label>
                        <select id="local-report-institution" v-model="reportInstitution" class="max-w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            <option v-for="institution in localReportInstitutions" :key="institution.id" :value="institution.id">{{ institution.name }}</option>
                                <option :value="null">Todas las instituciones (consolidado)</option>
                        </select>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 border-b border-gray-100 px-6 py-5"><CheckCircle2 class="h-5 w-5 text-green-600" /><h2 class="text-lg font-bold text-gray-900">{{ section.title }}</h2><span class="rounded-full bg-green-50 px-3 py-1 text-sm font-semibold text-green-700">{{ section.list.total }}</span><a :href="route('reports.closed-announcements.pdf', { announcement: selectedAnnouncementId, stage: section.key, institution_id: section.key === 'local' ? reportInstitution || undefined : undefined })" class="ml-auto inline-flex items-center gap-2 rounded-lg border border-[var(--institutional-primary)] px-4 py-2 text-xs font-bold text-[var(--institutional-primary)] shadow-sm hover:bg-blue-50"><Download class="h-4 w-4" />Descargar PDF</a></div>
                    <div class="overflow-x-auto"><table class="w-full min-w-[680px] text-left text-sm">
                        <thead class="bg-[var(--institutional-primary)] text-xs uppercase text-white"><tr><th scope="col" class="px-6 py-4">ID de solicitud</th><th scope="col" class="px-6 py-4">Docente</th><th scope="col" class="px-6 py-4">Institución</th><th scope="col" class="px-6 py-4">Correo electrónico</th></tr></thead>
                        <tbody class="divide-y divide-gray-100"><tr v-for="(teacher, index) in section.list.data" :key="teacher.id" class="hover:bg-gray-50"><td class="px-6 py-4">{{ (section.list.from ?? 1) + index }}</td><td class="px-6 py-4 font-medium text-gray-900">{{ teacher.name }}</td><td class="px-6 py-4 text-gray-600">{{ teacher.institution || 'Sin institución asignada' }}</td><td class="px-6 py-4 text-gray-600">{{ teacher.email }}</td></tr><tr v-if="!section.list.data.length"><td colspan="4" class="px-6 py-10 text-center text-gray-500">No hay docentes aprobados en esta etapa.</td></tr></tbody>
                    </table></div>
                    <div class="border-t border-gray-100 px-6 py-4"><Pagination :links="section.list.links" :total="section.list.total" :from="section.list.from" :to="section.list.to" /></div>
                </section>
            </template>
            </template>
        </div>
    </DynamicLayout>
</template>

<style scoped>
:deep(.vue-select-custom .vs__dropdown-toggle) {
    min-height: 45px;
    padding: 0.5rem;
    border: 1px solid #d1d5db;
    border-radius: 0.5rem;
    background: linear-gradient(to bottom, #fff, #f9fafb);
}

:deep(.vue-select-custom .vs__selected) {
    color: #374151;
    font-weight: 500;
}

:deep(.vue-select-custom .vs__dropdown-menu) {
    border: 1px solid #d1d5db;
    border-radius: 0.5rem;
}

:deep(.vue-select-custom .vs__dropdown-option--highlight) {
    background: var(--institutional-primary);
    color: white;
}

:deep(.vue-select-custom .vs__open-indicator) {
    fill: var(--institutional-primary);
    transform: scale(0.85);
}

:deep(.vue-select-custom .vs__actions) {
    padding-right: 4px;
}
</style>
