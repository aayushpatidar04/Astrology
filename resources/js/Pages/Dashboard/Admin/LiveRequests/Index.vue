<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { VueGoodTable } from "vue-good-table-next";
import "vue-good-table-next/dist/vue-good-table-next.css";
import dayjs from "dayjs";
import { ref, onMounted, onBeforeUnmount, computed } from 'vue';
import echo from '@/echo';
import { Icon } from '@iconify/vue';

const props = defineProps({
    requests: Object,
    stats: Object,
    filters: Object,
})

const rows = ref(props.requests?.data ?? []);
const paginator = ref(props.requests);
const filters = ref({ ...props.filters });
const channel = ref(null);

const statusBadgeClass = (status) => {
    switch (status) {
        case 'pending': return 'adm-badge adm-badge-yellow';
        case 'responded': return 'adm-badge adm-badge-green';
        case 'rejected': return 'adm-badge adm-badge-red';
        case 'ended': return 'adm-badge adm-badge-gray';
        default: return 'adm-badge adm-badge-gray';
    }
};

const typeLabel = (type) => type === 'call' ? 'Call' : 'Chat';

const columns = [
    { label: "Type", field: "type", sortable: true },
    { label: "Customer", field: "user_name", sortable: true },
    { label: "Astrologer", field: "astrologer_name", sortable: true },
    { label: "Room", field: "room_id", sortable: true },
    { label: "Status", field: "status", sortable: true },
    { label: "Started At", field: "started_at", sortable: true },
    { label: "Responded At", field: "responded_at", sortable: true },
    { label: "Ended At", field: "ended_at", sortable: true },
    { label: "Duration", field: "duration_seconds", sortable: true },
    { label: "Actions", field: "actions", sortable: false },
]

const findRowIndex = (id) => rows.value.findIndex(r => r.id === id);

const applyRealTimeUpdate = (payload) => {
    const { action, request } = payload || {};
    if (!request || !request.id) return;

    switch (action) {
        case 'created': {
            // Avoid duplicates if a row with same id already exists.
            if (findRowIndex(request.id) !== -1) return;
            rows.value.unshift(request);
            paginator.value = { ...paginator.value, total: (paginator.value?.total ?? 0) + 1 };
            break;
        }
        case 'responded':
        case 'rejected':
        case 'ended': {
            const idx = findRowIndex(request.id);
            if (idx !== -1) {
                rows.value[idx] = { ...rows.value[idx], ...request };
            }
            break;
        }
        case 'notify': {
            // Visual nudge handled by row styling; just ensure latest state.
            const idx = findRowIndex(request.id);
            if (idx !== -1) {
                rows.value[idx] = { ...rows.value[idx], ...request };
            }
            break;
        }
    }
};

const subscribeRealtime = () => {
    channel.value = echo.private('admin-live-requests')
        .listen('App\\Events\\AdminLiveRequestBroadcast', (e) => {
            applyRealTimeUpdate(e);
        })
        .listen('AdminLiveRequestBroadcast', (e) => {
            applyRealTimeUpdate(e);
        });
};

const unsubscribeRealtime = () => {
    if (channel.value) {
        echo.leave(channel.value);
        channel.value = null;
    }
};

onMounted(() => {
    subscribeRealtime();
});

onBeforeUnmount(() => {
    unsubscribeRealtime();
});

const handleFilter = () => {
    router.get(route('admin.live-requests.index'), {
        status: filters.value.status || null,
        type: filters.value.type || null,
    }, { preserveState: true });
};

const clearFilter = () => {
    filters.value = { status: null, type: null };
    router.get(route('admin.live-requests.index'), {}, { preserveState: true });
};

const markEnded = async (id) => {
    if (!confirm('Mark this request as ended?')) return;
    try {
        await axios.post(route('admin.live-requests.end', { liveRequest: id }));
        // Refresh list to reflect server state.
        router.get(route('admin.live-requests.index'), filters.value, { preserveState: true });
    } catch (e) {
        alert('Failed to mark as ended.');
    }
};

const notifyAstrologer = async (id) => {
    try {
        await axios.post(route('admin.live-requests.notify', { liveRequest: id }));
    } catch (e) {
        alert('Failed to notify astrologer.');
    }
};

</script>

<template>

    <Head title="Live Requests" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="adm-title">Live Chat &amp; Call Requests</h2>
        </template>

        <div class="adm-toolbar">
            <div class="adm-stats">
                <span class="adm-stat"><span class="adm-strong">{{ stats?.pending ?? 0 }}</span><span class="adm-muted adm-lc">Pending</span></span>
                <span class="adm-stat"><span class="adm-strong" style="color:#15803d">{{ stats?.responded ?? 0 }}</span><span class="adm-muted adm-lc">Responded</span></span>
                <span class="adm-stat"><span class="adm-strong" style="color:#b91c1c">{{ stats?.rejected ?? 0 }}</span><span class="adm-muted adm-lc">Rejected</span></span>
                <span class="adm-stat"><span class="adm-strong">{{ stats?.ended ?? 0 }}</span><span class="adm-muted adm-lc">Ended</span></span>
                <span class="adm-stat"><span class="adm-strong">{{ stats?.total ?? 0 }}</span><span class="adm-muted adm-lc">Total</span></span>
            </div>

            <div class="adm-filters">
                <select v-model="filters.status" class="adm-input" style="width:auto; min-width:140px; display:inline-block;">
                    <option value="">All status</option>
                    <option value="pending">Pending</option>
                    <option value="responded">Responded</option>
                    <option value="rejected">Rejected</option>
                    <option value="ended">Ended</option>
                </select>
                <select v-model="filters.type" class="adm-input" style="width:auto; min-width:140px; display:inline-block;">
                    <option value="">All types</option>
                    <option value="chat">Chat</option>
                    <option value="call">Call</option>
                </select>
                <button class="adm-btn adm-btn-sm" @click="handleFilter">Filter</button>
                <button class="adm-btn adm-btn-ghost adm-btn-sm" @click="clearFilter">Clear</button>
            </div>
        </div>

        <div class="adm-card adm-table">
            <VueGoodTable :columns="columns" :rows="rows" :paginate="true" :search-options="{ enabled: true }"
                :lineNumbers="true" :pagination-options="{ enabled: true, perPage: 10, dropdown: [10, 20, 50] }">
                <template #table-row="props">
                    <span v-if="props.column.field === 'type'">
                        <span class="adm-badge adm-badge-blue">{{ typeLabel(props.row.type) }}</span>
                    </span>
                    <span v-else-if="props.column.field === 'user_name'">
                        <div>
                            <span class="adm-strong">{{ props.row.user_name }}</span>
                            <span class="adm-muted adm-lc">{{ props.row.user_phone }}</span>
                        </div>
                    </span>
                    <span v-else-if="props.column.field === 'astrologer_name'">
                        <div>
                            <span class="adm-strong">{{ props.row.astrologer_name }}</span>
                            <span class="adm-muted adm-lc">{{ props.row.astrologer_phone }}</span>
                        </div>
                    </span>
                    <span v-else-if="props.column.field === 'room_id'">
                        {{ props.row.room ?? props.row.room_id ?? props.row.chat_id }}
                    </span>
                    <span v-else-if="props.column.field === 'status'">
                        <span :class="statusBadgeClass(props.row.status)">{{ props.row.status }}</span>
                    </span>
                    <span v-else-if="props.column.field === 'started_at'">
                        {{ dayjs(props.row.started_at).format("D MMM, YYYY HH:mm:ss") }}
                    </span>
                    <span v-else-if="props.column.field === 'responded_at'">
                        {{ props.row.responded_at ? dayjs(props.row.responded_at).format("D MMM, YYYY HH:mm:ss") : '-' }}
                    </span>
                    <span v-else-if="props.column.field === 'ended_at'">
                        {{ props.row.ended_at ? dayjs(props.row.ended_at).format("D MMM, YYYY HH:mm:ss") : '-' }}
                    </span>
                    <span v-else-if="props.column.field === 'duration_seconds'">
                        {{ props.row.duration_seconds !== null ? Math.round(props.row.duration_seconds / 60) + ' min' : '-' }}
                    </span>
                    <span v-else-if="props.column.field === 'actions'" class="adm-row">
                        <button v-if="props.row.status === 'pending'" class="adm-pill adm-pill-blue adm-btn-square" @click="notifyAstrologer(props.row.id)" title="Notify astrologer">
                            <Icon icon="mdi:bell" width="16" height="16" />
                        </button>
                        <button v-if="props.row.status !== 'ended'" class="adm-pill adm-pill-red adm-btn-square" @click="markEnded(props.row.id)" title="Mark ended">
                            <Icon icon="mdi:stop" width="16" height="16" />
                        </button>
                    </span>
                    <span v-else>
                        {{ props.formattedRow[props.column.field] }}
                    </span>
                </template>
            </VueGoodTable>

            <div v-if="rows.length === 0" class="adm-empty">
                No live requests found yet. When a user starts a chat or call, it will appear here in real time.
            </div>
        </div>

    </AuthenticatedLayout>
</template>

<style>
.adm-stats {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
    margin-bottom: 0.5rem;
}
.adm-stat {
    font-size: 0.85rem;
    font-weight: 600;
    color: #4b5563;
}
.adm-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    align-items: center;
}
</style>
