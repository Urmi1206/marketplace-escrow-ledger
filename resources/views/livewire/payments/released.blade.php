<div>
    <x-page-header
        title="Released Payments"
        subtitle="Escrow released to seller net of platform fee."
    />

    <x-card title="Released" subtitle="Status = released">
        <x-table hover>
            <x-slot:head>
                <tr>
                    <th>Reference</th>
                    <th>Status</th>
                    <th class="text-end">Seller amount</th>
                    <th class="text-end">Fee</th>
                    <th>Released at</th>
                </tr>
            </x-slot:head>
            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    No released payments.
                    <div class="mt-2">
                        <x-badge variant="success">released</x-badge>
                    </div>
                </td>
            </tr>
        </x-table>
    </x-card>
</div>
