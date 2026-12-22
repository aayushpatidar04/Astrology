<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head } from '@inertiajs/vue3';
import { VueGoodTable } from "vue-good-table-next";
import "vue-good-table-next/dist/vue-good-table-next.css";

const props = defineProps({
    recharges: Object,
})

const columns = [
    { label: "User", field: "user.name", sortable: true },
    { label: "Package", field: "package.label", sortable: true },
    { label: "Amount", field: "amount", sortable: true },
    { label: "Bonus", field: "bonus_amount", sortable: true },
    { label: "Payable", field: "payable_amount", sortable: true },
    { label: "Gateway", field: "payment_gateway", sortable: true },
    { label: "Reference", field: "transaction_ref", sortable: true },
    { label: "Date", field: "created_at", sortable: true },
]
</script>

<template>

    <Head title="User Recharges" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="adm-title">User Recharges</h2>
        </template>

        <div class="adm-toolbar">
            <p class="adm-sub">Successful recharge orders placed by users.</p>
        </div>

        <div class="adm-card adm-table">
            <VueGoodTable :columns="columns" :rows="recharges.data" :paginate="true"
                :search-options="{ enabled: true }" :lineNumbers="true"
                :pagination-options="{ enabled: true, perPage: 10 }">
                <template #table-row="props">
                    <span v-if="props.column.field === 'user.name'" class="adm-strong">
                        {{ props.row.user.name }}
                        <span class="adm-muted adm-lc">({{ props.row.user.phone }})</span>
                    </span>
                    <span v-else-if="props.column.field === 'package.label'">
                        {{ props.row.package.label ?? ('Package #' + props.row.recharge_package_id) }}
                        <span v-if="props.row.package.type" class="adm-muted adm-lc">({{ props.row.package.type }})</span>
                    </span>
                    <span v-else-if="props.column.field === 'amount'" class="adm-strong" style="color: #15803d">
                        ₹{{ props.row.amount }}
                    </span>
                    <span v-else-if="props.column.field === 'bonus_amount'">
                        <span v-if="props.row.bonus_amount">₹{{ props.row.bonus_amount }}</span>
                        <span v-else class="adm-muted">-</span>
                    </span>
                    <span v-else-if="props.column.field === 'payable_amount'" class="adm-strong">
                        ₹{{ props.row.payable_amount }}
                    </span>
                    <span v-else-if="props.column.field === 'payment_gateway'">
                        <span class="adm-badge">{{ props.row.payment_gateway }}</span>
                    </span>
                    <span v-else-if="props.column.field === 'transaction_ref'" class="adm-muted">
                        {{ props.row.transaction_ref ?? '-' }}
                    </span>
                    <span v-else>
                        {{ props.formattedRow[props.column.field] }}
                    </span>
                </template>
            </VueGoodTable>
        </div>
    </AuthenticatedLayout>
</template>
