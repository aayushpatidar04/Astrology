<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { Head, Link } from '@inertiajs/vue3'
import { VueGoodTable } from "vue-good-table-next"
import "vue-good-table-next/dist/vue-good-table-next.css"
import dayjs from "dayjs"

const props = defineProps({
    astrologer: Object,
    transactions: Array,
})

const columns = [
    { label: "Type", field: "type", sortable: true },
    { label: "User", field: "user_name", sortable: true },
    { label: "Source", field: "source_type", sortable: true },
    { label: "Source ID", field: "source_id", sortable: true },
    { label: "Description", field: "description", sortable: true },
    { label: "Amount", field: "amount", sortable: true },
    { label: "Balance After", field: "balance_after", sortable: true },
    { label: "Date", field: "created_at", sortable: true },
]
</script>

<template>
    <Head title="Wallet History" />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="adm-title">Wallet History — {{ props.astrologer?.user?.name }}</h2>
        </template>
        <div class="adm-toolbar">
            <p class="adm-sub">Earnings (chat/call) and payouts for this astrologer.</p>
        </div>
        <div class="adm-card adm-table">
            <VueGoodTable :columns="columns" :rows="transactions" :paginate="true"
                :search-options="{ enabled: true }" :lineNumbers="true"
                :pagination-options="{ enabled: true, perPage: 10 }">
                <template #table-row="props">
                    <span v-if="props.column.field === 'type'">
                        <span class="adm-badge" :class="props.row.type === 'earning' ? 'adm-badge-green' : 'adm-badge-red'">
                            {{ props.row.type }}
                        </span>
                    </span>
                    <span v-else-if="props.column.field === 'amount'" class="adm-strong">
                        ₹{{ props.row.amount }}
                    </span>
                    <span v-else-if="props.column.field === 'balance_after'">
                        ₹{{ props.row.balance_after }}
                    </span>
                    <span v-else-if="props.column.field === 'created_at'">
                        {{ dayjs(props.row.created_at).format("D MMM, YYYY HH:mm:ss") }}
                    </span>
                    <span v-else>
                        {{ props.formattedRow[props.column.field] }}
                    </span>
                </template>
            </VueGoodTable>
        </div>
    </AuthenticatedLayout>
</template>
