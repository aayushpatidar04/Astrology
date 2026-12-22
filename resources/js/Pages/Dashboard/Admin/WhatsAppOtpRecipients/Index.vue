<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head } from '@inertiajs/vue3';
import { VueGoodTable } from "vue-good-table-next";
import "vue-good-table-next/dist/vue-good-table-next.css";
import dayjs from "dayjs";

const props = defineProps({
    recipients: Object,
})

const columns = [
    { label: "Phone", field: "phone", sortable: true },
    { label: "OTP Sent At", field: "sent_at", sortable: true },
    { label: "First Seen", field: "created_at", sortable: true },
    { label: "Last Updated", field: "updated_at", sortable: true },
]

</script>

<template>

    <Head title="OTP Recipients" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="adm-title">WhatsApp OTP Recipients</h2>
        </template>

        <div class="adm-toolbar">
            <p class="adm-sub">Unique phone numbers that have received an OTP via WhatsApp.</p>
        </div>

        <div class="adm-card adm-table">
            <VueGoodTable :columns="columns" :rows="recipients.data" :paginate="true" :search-options="{ enabled: true }"
                :lineNumbers="true" :pagination-options="{ enabled: true, perPage: 10 }">
                <template #table-row="props">
                    <span v-if="props.column.field === 'phone'">
                        <span class="adm-strong adm-lc">{{ props.row.phone }}</span>
                    </span>
                    <span v-else-if="props.column.field === 'sent_at'">
                        {{ dayjs(props.row.sent_at).format("D MMM, YYYY HH:mm:ss") }}
                    </span>
                    <span v-else-if="props.column.field === 'created_at'">
                        {{ dayjs(props.row.created_at).format("D MMM, YYYY HH:mm:ss") }}
                    </span>
                    <span v-else-if="props.column.field === 'updated_at'">
                        {{ dayjs(props.row.updated_at).format("D MMM, YYYY HH:mm:ss") }}
                    </span>
                    <span v-else>
                        {{ props.formattedRow[props.column.field] }}
                    </span>
                </template>
            </VueGoodTable>

            <div v-if="recipients.total === 0" class="adm-empty">
                No OTP recipients found yet.
            </div>
        </div>

    </AuthenticatedLayout>
</template>
