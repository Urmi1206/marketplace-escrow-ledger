<div>
    <x-page-header
        title="Refunds"
        subtitle="Full and partial escrow refunds to buyers."
    />

    <x-card title="Refund history" subtitle="Status = refunded / partially_refunded">
        <x-table hover>
            <x-slot:head>
                <tr>
                    <th>Reference</th>
                    <th>Status</th>
                    <th class="text-end">Refunded</th>
                    <th class="text-end">Remaining</th>
                    <th>Refunded at</th>
                </tr>
            </x-slot:head>
            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    No refunds yet.
                    <div class="mt-2">
                        <x-badge variant="warning">refunded</x-badge>
                    </div>
                </td>
            </tr>
        </x-table>
    </x-card>
</div>
