<div>
    <x-page-header
        title="Captured Payments"
        subtitle="Funds held in escrow after capture."
    />

    <x-card title="Captured" subtitle="Status = captured">
        <x-table hover>
            <x-slot:head>
                <tr>
                    <th>Reference</th>
                    <th>Status</th>
                    <th class="text-end">Amount</th>
                    <th>Captured at</th>
                    <th></th>
                </tr>
            </x-slot:head>
            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    No captured payments.
                    <div class="mt-2">
                        <x-badge variant="secondary">captured</x-badge>
                    </div>
                </td>
            </tr>
        </x-table>
    </x-card>
</div>
